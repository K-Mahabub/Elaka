</main>
<?php if (!empty($bareLayout)): ?>
<footer class="footer">
    <div class="footer-inner">
        <span>English (UK)</span><span>বাংলা</span>
        <hr>
        <span><strong><?= e(config('app_name')) ?></strong> — what's happening where you are.</span>
        <span>Locations on maps are approximate to protect privacy.</span>
        <span><?= e(config('app_name')) ?> © <?= date('Y') ?></span>
    </div>
</footer>
<?php endif; ?>
<?php $gmapsKey = (string)config('google_maps_key', ''); ?>
<?php if (!empty($needsMap) && $gmapsKey === ''): ?>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
            integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<?php endif; ?>
<?php if (!empty($needsMap) && $gmapsKey !== ''): ?>
    <script data-gmaps defer src="https://maps.googleapis.com/maps/api/js?key=<?= e(urlencode($gmapsKey)) ?>&loading=async&callback=elakaMapsReady"></script>
<?php endif; ?>
<script src="assets/js/app.js?v=6"></script>
<?php if (empty($bareLayout) && empty($inCall)): /* incoming-call popup for logged-in pages */ ?>
    <script src="assets/js/ring.js?v=1"></script>
<?php endif; ?>
<?php foreach ($extraScripts ?? [] as $src): /* optional per-page scripts, e.g. the pet board */ ?>
    <script src="<?= e($src) ?>"<?= str_starts_with($src, 'https://') ? ' crossorigin=""' : '' ?>></script>
<?php endforeach; ?>
</body>
</html>
