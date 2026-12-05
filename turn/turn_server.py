#!/usr/bin/env python3
"""
Elaka TURN relay: a small, self-hosted TURN server (RFC 5766 subset) for Elaka voice / video calls.
Pure Python 3.8+ standard library, no third-party packages or services.

Why: browsers try to connect calls directly. Between different networks (mobile data, university Wi-Fi)
that often fails; a TURN relay passes the audio/video through a machine both sides can reach.

Run it on a machine with a PUBLIC IP (normally the same server that hosts Elaka):

    ELAKA_TURN_SECRET='long-random-string' python3 turn/turn_server.py --public-ip 203.0.113.10

and give PHP the same secret + the server's address (config.php → 'turn').
Open these ports in the firewall:  3478/udp, 3478/tcp, and the relay range (default 49160-49360/udp).

Options (or environment variables):
    --secret        ELAKA_TURN_SECRET   shared with config.php; credentials are HMAC-signed by PHP
    --public-ip     ELAKA_TURN_PUBLIC_IP  address the browsers reach this machine on (needed behind NAT / on cloud VMs)
    --listen        ELAKA_TURN_LISTEN   local address to bind (default 0.0.0.0)
    --port          ELAKA_TURN_PORT     STUN/TURN port, UDP and TCP (default 3478)
    --min-port / --max-port             relay port range (default 49160-49360)
    --realm                              (default elaka)
    --allow-private-peers                allow relaying to private/LAN addresses (testing on one network only)

Example systemd unit (/etc/systemd/system/elaka-turn.service):
    [Service]
    Environment=ELAKA_TURN_SECRET=long-random-string
    ExecStart=/usr/bin/python3 /var/www/elaka/turn/turn_server.py --public-ip 203.0.113.10
    Restart=always
    [Install]
    WantedBy=multi-user.target
"""
import argparse
import asyncio
import base64
import hashlib
import hmac
import ipaddress
import logging
import os
import random
import secrets
import socket
import struct
import sys
import time
import zlib

log = logging.getLogger('elaka-turn')

MAGIC = 0x2112A442
FINGERPRINT_XOR = 0x5354554E

# Methods
BINDING, ALLOCATE, REFRESH, SEND, DATA, CREATE_PERMISSION, CHANNEL_BIND = 0x001, 0x003, 0x004, 0x006, 0x007, 0x008, 0x009
# Classes
REQUEST, INDICATION, SUCCESS, ERROR = 0, 1, 2, 3

# Attributes
A_MAPPED_ADDRESS = 0x0001
A_USERNAME = 0x0006
A_MESSAGE_INTEGRITY = 0x0008
A_ERROR_CODE = 0x0009
A_UNKNOWN_ATTRIBUTES = 0x000A
A_CHANNEL_NUMBER = 0x000C
A_LIFETIME = 0x000D
A_XOR_PEER_ADDRESS = 0x0012
A_DATA = 0x0013
A_REALM = 0x0014
A_NONCE = 0x0015
A_XOR_RELAYED_ADDRESS = 0x0016
A_REQUESTED_ADDRESS_FAMILY = 0x0017
A_EVEN_PORT = 0x0018
A_REQUESTED_TRANSPORT = 0x0019
A_DONT_FRAGMENT = 0x001A
A_XOR_MAPPED_ADDRESS = 0x0020
A_RESERVATION_TOKEN = 0x0022
A_SOFTWARE = 0x8022
A_FINGERPRINT = 0x8028

SOFTWARE = b'Elaka TURN 1.0'
DEFAULT_LIFETIME = 600
MAX_LIFETIME = 3600
PERMISSION_LIFETIME = 300
CHANNEL_LIFETIME = 600
NONCE_LIFETIME = 3600
MAX_ALLOCS_PER_USER = 40  # group calls: one connection per other person, each may hold a UDP + TCP allocation
MAX_ALLOCS_TOTAL = 500


# ---------------------------------------------------------------- STUN encoding

def msg_type(method, cls):
    return (method & 0x000F) | ((method & 0x0070) << 1) | ((method & 0x0F80) << 2) | ((cls & 1) << 4) | ((cls & 2) << 7)


def split_type(t):
    method = (t & 0x000F) | ((t >> 1) & 0x0070) | ((t >> 2) & 0x0F80)
    cls = ((t >> 4) & 1) | ((t >> 7) & 2)
    return method, cls


def attr(t, value):
    return struct.pack('!HH', t, len(value)) + value + b'\0' * (-len(value) % 4)


def encode(method, cls, txid, attrs, key=None):
    """Build a STUN message; adds MESSAGE-INTEGRITY when key is given, and always FINGERPRINT."""
    t = msg_type(method, cls)
    body = b''.join(attr(k, v) for k, v in attrs)
    if key is not None:
        head = struct.pack('!HHI', t, len(body) + 24, MAGIC) + txid
        body += attr(A_MESSAGE_INTEGRITY, hmac.new(key, head + body, hashlib.sha1).digest())
    head = struct.pack('!HHI', t, len(body) + 8, MAGIC) + txid
    body += attr(A_FINGERPRINT, struct.pack('!I', (zlib.crc32(head + body) ^ FINGERPRINT_XOR) & 0xFFFFFFFF))
    return struct.pack('!HHI', t, len(body), MAGIC) + txid + body


class Message:
    __slots__ = ('method', 'cls', 'txid', 'attrs', 'raw', 'mi_offset')

    def get(self, t):
        for k, v in self.attrs:
            if k == t:
                return v
        return None

    def get_all(self, t):
        return [v for k, v in self.attrs if k == t]


def parse(data):
    if len(data) < 20 or data[0] & 0xC0:
        return None
    t, length, cookie = struct.unpack_from('!HHI', data)
    if cookie != MAGIC or length % 4 or len(data) < 20 + length:
        return None
    m = Message()
    m.method, m.cls = split_type(t)
    m.txid = data[8:20]
    m.raw = data[:20 + length]
    m.attrs = []
    m.mi_offset = None
    pos = 20
    while pos + 4 <= 20 + length:
        k, ln = struct.unpack_from('!HH', data, pos)
        v = data[pos + 4:pos + 4 + ln]
        if len(v) < ln:
            return None
        if k == A_MESSAGE_INTEGRITY:
            m.mi_offset = pos
        if m.mi_offset is None or k in (A_MESSAGE_INTEGRITY, A_FINGERPRINT):
            m.attrs.append((k, v))  # attributes after MESSAGE-INTEGRITY (except FINGERPRINT) are ignored
        pos += 4 + ln + (-ln % 4)
    return m


def integrity_ok(m, key):
    if m.mi_offset is None:
        return False
    raw = bytearray(m.raw[:m.mi_offset])
    struct.pack_into('!H', raw, 2, m.mi_offset - 20 + 24)
    expected = hmac.new(key, bytes(raw), hashlib.sha1).digest()
    return hmac.compare_digest(expected, m.get(A_MESSAGE_INTEGRITY) or b'')


def xor_address(ip, port, txid):
    a = ipaddress.ip_address(ip)
    xport = port ^ (MAGIC >> 16)
    if a.version == 4:
        return struct.pack('!BBHI', 0, 1, xport, int(a) ^ MAGIC)
    mask = struct.pack('!I', MAGIC) + txid
    return struct.pack('!BBH', 0, 2, xport) + bytes(x ^ y for x, y in zip(a.packed, mask))


def parse_xor_address(v, txid):
    if not v or len(v) < 8:
        return None
    family = v[1]
    port = struct.unpack_from('!H', v, 2)[0] ^ (MAGIC >> 16)
    if family == 1:
        return str(ipaddress.IPv4Address(struct.unpack_from('!I', v, 4)[0] ^ MAGIC)), port
    if family == 2 and len(v) >= 20:
        mask = struct.pack('!I', MAGIC) + txid
        return str(ipaddress.IPv6Address(bytes(x ^ y for x, y in zip(v[4:20], mask)))), port
    return None


def error_attr(code, reason):
    return A_ERROR_CODE, struct.pack('!HBB', 0, code // 100, code % 100) + reason.encode()


# ---------------------------------------------------------------- allocations

class Allocation:
    def __init__(self, server, client_key, send, is_tcp, username, key, sock, port, lifetime):
        self.server = server
        self.client_key = client_key
        self.send_to_client = send
        self.is_tcp = is_tcp
        self.username = username
        self.key = key
        self.sock = sock
        self.port = port
        self.expires = time.monotonic() + lifetime
        self.permissions = {}   # peer ip -> expiry
        self.channels = {}      # channel number -> [(ip, port), expiry]
        self.peer_channel = {}  # (ip, port) -> channel number
        self.last_txid = None
        self.last_response = None

    def permitted(self, ip):
        exp = self.permissions.get(ip)
        return exp is not None and exp > time.monotonic()

    def relay_to_peer(self, payload, peer):
        """Data from the browser, out of our relay port towards the peer."""
        if not self.permitted(peer[0]):
            return
        target = self.server.local_allocation(peer)
        if target is not None:
            # Both callers use this server: hand the packet over directly (no hairpin through the NAT).
            target.data_from_peer(payload, (self.server.public_ip, self.port))
            return
        try:
            self.sock.sendto(payload, peer)
        except OSError as e:
            log.debug('sendto %s failed: %s', peer, e)

    def data_from_peer(self, payload, peer):
        """Data that arrived on our relay port: wrap it and pass it to the browser."""
        if not self.permitted(peer[0]):
            return
        num = self.peer_channel.get(peer)
        if num is not None and self.channels.get(num, (None, 0))[1] > time.monotonic():
            frame = struct.pack('!HH', num, len(payload)) + payload
            if self.is_tcp:
                frame += b'\0' * (-len(frame) % 4)
        else:
            txid = secrets.token_bytes(12)
            frame = encode(DATA, INDICATION, txid, [(A_XOR_PEER_ADDRESS, xor_address(peer[0], peer[1], txid)), (A_DATA, payload)])
        self.send_to_client(frame)

    def on_readable(self):
        for _ in range(64):  # drain a burst
            try:
                payload, peer = self.sock.recvfrom(65535)
            except (BlockingIOError, InterruptedError):
                return
            except OSError:
                return
            self.data_from_peer(payload, (peer[0], peer[1]))

    def close(self):
        try:
            self.server.loop.remove_reader(self.sock.fileno())
        except (ValueError, OSError):
            pass
        self.sock.close()


class TurnServer:
    def __init__(self, args):
        self.secret = args.secret.encode()
        self.realm = args.realm.encode()
        self.listen = args.listen
        self.port = args.port
        self.public_ip = args.public_ip
        self.min_port, self.max_port = args.min_port, args.max_port
        self.allow_private = args.allow_private_peers
        self.nonce_key = secrets.token_bytes(16)
        self.allocations = {}   # client key -> Allocation
        self.by_port = {}       # relay port -> Allocation
        self.loop = None

    # ---- credentials (TURN REST API style: username "expiry:user", password = base64(HMAC-SHA1(secret, username)))

    def password_for(self, username):
        try:
            expiry = int(username.split(':', 1)[0])
        except ValueError:
            return None
        if expiry < time.time():
            return None
        return base64.b64encode(hmac.new(self.secret, username.encode(), hashlib.sha1).digest())

    def make_nonce(self):
        ts = format(int(time.time()), 'x').encode()
        return ts + b'-' + hmac.new(self.nonce_key, ts, hashlib.sha256).hexdigest()[:16].encode()

    def nonce_fresh(self, nonce):
        try:
            ts, sig = nonce.split(b'-', 1)
            fresh = int(ts, 16) > time.time() - NONCE_LIFETIME
        except ValueError:
            return False
        return fresh and hmac.compare_digest(sig, hmac.new(self.nonce_key, ts, hashlib.sha256).hexdigest()[:16].encode())

    def peer_allowed(self, ip):
        a = ipaddress.ip_address(ip)
        if a.version != 4:
            return False
        if self.allow_private:
            return not a.is_unspecified and not a.is_multicast
        if ip == self.public_ip:
            return True  # the other caller's relay on this same server
        return a.is_global

    def local_allocation(self, peer):
        return self.by_port.get(peer[1]) if peer[0] == self.public_ip else None

    # ---- entry point for every packet from a browser

    def handle(self, data, client_key, client_addr, send, is_tcp):
        if not data:
            return
        if data[0] & 0xC0 == 0x40:  # ChannelData
            alloc = self.allocations.get(client_key)
            if alloc is None or len(data) < 4:
                return
            num, ln = struct.unpack_from('!HH', data)
            ch = alloc.channels.get(num)
            if ch and ch[1] > time.monotonic():
                alloc.relay_to_peer(data[4:4 + ln], ch[0])
            return
        m = parse(data)
        if m is None:
            return
        if m.cls == REQUEST:
            self.handle_request(m, client_key, client_addr, send, is_tcp)
        elif m.cls == INDICATION and m.method == SEND:
            alloc = self.allocations.get(client_key)
            peer = parse_xor_address(m.get(A_XOR_PEER_ADDRESS), m.txid)
            payload = m.get(A_DATA)
            if alloc and peer and payload is not None:
                alloc.relay_to_peer(payload, peer)

    def reply(self, send, m, cls, attrs, key=None):
        send(encode(m.method, cls, m.txid, attrs + [(A_SOFTWARE, SOFTWARE)], key))

    def handle_request(self, m, client_key, client_addr, send, is_tcp):
        if m.method == BINDING:
            self.reply(send, m, SUCCESS, [(A_XOR_MAPPED_ADDRESS, xor_address(client_addr[0], client_addr[1], m.txid))])
            return
        if m.method not in (ALLOCATE, REFRESH, CREATE_PERMISSION, CHANNEL_BIND):
            self.reply(send, m, ERROR, [error_attr(400, 'Bad Request')])
            return

        # Long-term credential check.
        username, nonce, mi = m.get(A_USERNAME), m.get(A_NONCE), m.get(A_MESSAGE_INTEGRITY)
        challenge = [(A_REALM, self.realm), (A_NONCE, self.make_nonce())]
        if not (username and nonce and mi):
            self.reply(send, m, ERROR, [error_attr(401, 'Unauthorized')] + challenge)
            return
        if not self.nonce_fresh(nonce):
            self.reply(send, m, ERROR, [error_attr(438, 'Stale Nonce')] + challenge)
            return
        user = username.decode(errors='replace')
        password = self.password_for(user)
        key = hashlib.md5(username + b':' + self.realm + b':' + (password or b'')).digest()
        if password is None or not integrity_ok(m, key):
            self.reply(send, m, ERROR, [error_attr(401, 'Unauthorized')] + challenge)
            return

        alloc = self.allocations.get(client_key)
        if m.method == ALLOCATE:
            self.allocate(m, alloc, client_key, client_addr, send, is_tcp, user, key)
            return
        if alloc is None or alloc.username != user:
            self.reply(send, m, ERROR, [error_attr(437, 'Allocation Mismatch')], key)
            return
        if m.method == REFRESH:
            self.refresh(m, alloc, send, key)
        elif m.method == CREATE_PERMISSION:
            self.create_permission(m, alloc, send, key)
        else:
            self.channel_bind(m, alloc, send, key)

    def allocate(self, m, alloc, client_key, client_addr, send, is_tcp, user, key):
        if alloc is not None:
            if alloc.last_txid == m.txid and alloc.last_response:
                send(alloc.last_response)  # retransmitted request
            else:
                self.reply(send, m, ERROR, [error_attr(437, 'Allocation Mismatch')], key)
            return
        transport = m.get(A_REQUESTED_TRANSPORT)
        if not transport or transport[0] != 17:
            self.reply(send, m, ERROR, [error_attr(442, 'Unsupported Transport Protocol')], key)
            return
        family = m.get(A_REQUESTED_ADDRESS_FAMILY)
        if family and family[0] != 1:
            self.reply(send, m, ERROR, [error_attr(440, 'Address Family not Supported')], key)
            return
        if m.get(A_EVEN_PORT) is not None or m.get(A_RESERVATION_TOKEN) is not None:
            self.reply(send, m, ERROR, [error_attr(508, 'Insufficient Capacity')], key)
            return
        mine = sum(1 for a in self.allocations.values() if a.username == user)
        if mine >= MAX_ALLOCS_PER_USER or len(self.allocations) >= MAX_ALLOCS_TOTAL:
            self.reply(send, m, ERROR, [error_attr(486, 'Allocation Quota Reached')], key)
            return
        sock, port = self.open_relay_socket()
        if sock is None:
            self.reply(send, m, ERROR, [error_attr(508, 'Insufficient Capacity')], key)
            return
        lifetime = self.lifetime(m)
        alloc = Allocation(self, client_key, send, is_tcp, user, key, sock, port, lifetime)
        self.allocations[client_key] = alloc
        self.by_port[port] = alloc
        self.loop.add_reader(sock.fileno(), alloc.on_readable)
        response = encode(ALLOCATE, SUCCESS, m.txid, [
            (A_XOR_RELAYED_ADDRESS, xor_address(self.public_ip, port, m.txid)),
            (A_LIFETIME, struct.pack('!I', lifetime)),
            (A_XOR_MAPPED_ADDRESS, xor_address(client_addr[0], client_addr[1], m.txid)),
            (A_SOFTWARE, SOFTWARE),
        ], key)
        alloc.last_txid, alloc.last_response = m.txid, response
        send(response)
        log.info('allocated %s:%d for %s (%s %s:%d)', self.public_ip, port, user,
                 'tcp' if is_tcp else 'udp', client_addr[0], client_addr[1])

    def lifetime(self, m):
        v = m.get(A_LIFETIME)
        requested = struct.unpack('!I', v[:4])[0] if v and len(v) >= 4 else DEFAULT_LIFETIME
        return min(max(requested, DEFAULT_LIFETIME), MAX_LIFETIME) if requested else 0

    def refresh(self, m, alloc, send, key):
        lifetime = self.lifetime(m)
        if lifetime == 0:
            self.free(alloc)
        else:
            alloc.expires = time.monotonic() + lifetime
        self.reply(send, m, SUCCESS, [(A_LIFETIME, struct.pack('!I', lifetime))], key)

    def create_permission(self, m, alloc, send, key):
        peers = [parse_xor_address(v, m.txid) for v in m.get_all(A_XOR_PEER_ADDRESS)]
        if not peers or None in peers:
            self.reply(send, m, ERROR, [error_attr(400, 'Bad Request')], key)
            return
        for ip, _ in peers:
            if ':' in ip:
                self.reply(send, m, ERROR, [error_attr(443, 'Peer Address Family Mismatch')], key)
                return
            if not self.peer_allowed(ip):
                self.reply(send, m, ERROR, [error_attr(403, 'Forbidden')], key)
                return
        until = time.monotonic() + PERMISSION_LIFETIME
        for ip, _ in peers:
            alloc.permissions[ip] = until
        self.reply(send, m, SUCCESS, [], key)

    def channel_bind(self, m, alloc, send, key):
        num_v = m.get(A_CHANNEL_NUMBER)
        peer = parse_xor_address(m.get(A_XOR_PEER_ADDRESS), m.txid)
        num = struct.unpack('!H', num_v[:2])[0] if num_v and len(num_v) >= 2 else 0
        if not (0x4000 <= num <= 0x7FFF) or peer is None:
            self.reply(send, m, ERROR, [error_attr(400, 'Bad Request')], key)
            return
        if ':' in peer[0]:
            self.reply(send, m, ERROR, [error_attr(443, 'Peer Address Family Mismatch')], key)
            return
        if not self.peer_allowed(peer[0]):
            self.reply(send, m, ERROR, [error_attr(403, 'Forbidden')], key)
            return
        bound = alloc.channels.get(num)
        other = alloc.peer_channel.get(peer)
        if (bound and bound[0] != peer) or (other is not None and other != num):
            self.reply(send, m, ERROR, [error_attr(400, 'Bad Request')], key)
            return
        now = time.monotonic()
        alloc.channels[num] = [peer, now + CHANNEL_LIFETIME]
        alloc.peer_channel[peer] = num
        alloc.permissions[peer[0]] = max(alloc.permissions.get(peer[0], 0), now + PERMISSION_LIFETIME)
        self.reply(send, m, SUCCESS, [], key)

    def open_relay_socket(self):
        ports = list(range(self.min_port, self.max_port + 1))
        random.shuffle(ports)
        for port in ports:
            if port in self.by_port:
                continue
            sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
            try:
                sock.bind((self.listen, port))
            except OSError:
                sock.close()
                continue
            sock.setblocking(False)
            return sock, port
        return None, None

    def free(self, alloc):
        if self.allocations.get(alloc.client_key) is alloc:
            del self.allocations[alloc.client_key]
        if self.by_port.get(alloc.port) is alloc:
            del self.by_port[alloc.port]
        alloc.close()
        log.info('freed %s:%d (%s)', self.public_ip, alloc.port, alloc.username)

    def drop_client(self, client_key):
        alloc = self.allocations.get(client_key)
        if alloc:
            self.free(alloc)

    async def housekeeping(self):
        while True:
            await asyncio.sleep(30)
            now = time.monotonic()
            for alloc in list(self.allocations.values()):
                if alloc.expires <= now:
                    self.free(alloc)
                    continue
                alloc.permissions = {ip: e for ip, e in alloc.permissions.items() if e > now}
                for num, (peer, e) in list(alloc.channels.items()):
                    if e <= now:
                        del alloc.channels[num]
                        alloc.peer_channel.pop(peer, None)


# ---------------------------------------------------------------- listeners

class UdpListener(asyncio.DatagramProtocol):
    def __init__(self, server):
        self.server = server
        self.transport = None

    def connection_made(self, transport):
        self.transport = transport

    def datagram_received(self, data, addr):
        addr = (addr[0], addr[1])
        self.server.handle(data, ('udp', addr), addr, lambda b, a=addr: self.transport.sendto(b, a), False)


async def tcp_client(server, reader, writer):
    peer = writer.get_extra_info('peername')
    addr = (peer[0], peer[1])
    key = ('tcp', addr, id(writer))

    def send(b):
        if not writer.is_closing():
            writer.write(b)

    try:
        while True:
            head = await reader.readexactly(4)
            if head[0] & 0xC0 == 0x40:   # ChannelData: 4-byte header + data, padded to 4 on TCP
                ln = struct.unpack_from('!H', head, 2)[0]
                rest = await reader.readexactly(ln + (-ln % 4))
                frame = head + rest[:ln]
            else:                         # STUN: 20-byte header + body
                ln = struct.unpack_from('!H', head, 2)[0]
                if ln > 65535 - 20:
                    break
                frame = head + await reader.readexactly(16 + ln)
            server.handle(frame, key, addr, send, True)
    except (asyncio.IncompleteReadError, ConnectionError, OSError):
        pass
    finally:
        server.drop_client(key)
        writer.close()


async def main(args):
    server = TurnServer(args)
    server.loop = asyncio.get_running_loop()
    await server.loop.create_datagram_endpoint(lambda: UdpListener(server), local_addr=(args.listen, args.port))
    tcp = await asyncio.start_server(lambda r, w: tcp_client(server, r, w), args.listen, args.port)
    log.info('Elaka TURN listening on %s:%d (udp+tcp), public address %s, relay ports %d-%d%s',
             args.listen, args.port, args.public_ip, args.min_port, args.max_port,
             ', private peers allowed' if args.allow_private_peers else '')
    asyncio.ensure_future(server.housekeeping())
    async with tcp:
        await tcp.serve_forever()


def guess_public_ip():
    """The address this machine uses for outgoing traffic (correct on servers with a public IP)."""
    s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    try:
        s.connect(('192.0.2.1', 9))  # TEST-NET address: nothing is sent
        return s.getsockname()[0]
    finally:
        s.close()


if __name__ == '__main__':
    env = os.environ.get
    p = argparse.ArgumentParser(description='Elaka TURN relay server')
    p.add_argument('--secret', default=env('ELAKA_TURN_SECRET', ''))
    p.add_argument('--public-ip', default=env('ELAKA_TURN_PUBLIC_IP', ''))
    p.add_argument('--listen', default=env('ELAKA_TURN_LISTEN', '0.0.0.0'))
    p.add_argument('--port', type=int, default=int(env('ELAKA_TURN_PORT', '3478')))
    p.add_argument('--min-port', type=int, default=49160)
    p.add_argument('--max-port', type=int, default=49360)
    p.add_argument('--realm', default='elaka')
    p.add_argument('--allow-private-peers', action='store_true')
    p.add_argument('-v', '--verbose', action='store_true')
    a = p.parse_args()
    logging.basicConfig(level=logging.DEBUG if a.verbose else logging.INFO, format='%(asctime)s %(levelname)s %(message)s')
    if not a.secret:
        p.error('set --secret or ELAKA_TURN_SECRET (the same value as in config.php)')
    a.public_ip = a.public_ip or guess_public_ip()
    if sys.platform == 'win32':
        asyncio.set_event_loop_policy(asyncio.WindowsSelectorEventLoopPolicy())  # add_reader needs a selector loop
    try:
        asyncio.run(main(a))
    except KeyboardInterrupt:
        pass
