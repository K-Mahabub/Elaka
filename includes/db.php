<?php
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config('db');
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['name'], $c['charset']);
        try {
            $pdo = new PDO($dsn, $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => true,
            ]);
        } catch (PDOException $e) {
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, 'Database connection failed: ' . $e->getMessage() . PHP_EOL);
                exit(1);
            }
            http_response_code(500);
            echo '<!doctype html><meta charset="utf-8"><title>Database error</title>'
                . '<div style="font-family:sans-serif;max-width:560px;margin:60px auto">'
                . '<h2>Cannot connect to the database</h2>'
                . '<p>Check the credentials in <code>config.php</code>, then run '
                . '<a href="install.php">install.php</a>.</p>'
                . '<p style="color:#888">' . htmlspecialchars($e->getMessage()) . '</p></div>';
            exit;
        }
        // Keep MySQL NOW() in the same timezone as PHP.
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }
    return $pdo;
}

/** Prepare + execute a query in one step. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}
