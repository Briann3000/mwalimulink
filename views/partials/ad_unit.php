<?php
/**
 * Reusable Responsive Google AdSense Slot Partial
 *
 * Usage:
 *   $adSlot = '1234567890'; // Ad unit slot ID from Google AdSense
 *   $adFormat = 'auto';     // Optional: 'auto', 'fluid', 'rectangle', 'horizontal'
 *   $adMinHeight = '100px'; // Optional: reserved min-height to prevent CLS
 *   include __DIR__ . '/partials/ad_unit.php';
 *
 * Renders nothing unless ADSENSE_CLIENT_ID and $adSlot are set, the site is in
 * production (non-localhost), and the current page is public & indexable.
 */
$__adClient = trim((string) (function_exists('env') ? env('ADSENSE_CLIENT_ID', '') : ''));
$__adSlot = trim((string) ($adSlot ?? ''));
$__adHost = $_SERVER['HTTP_HOST'] ?? '';
$__adIsLocal = str_contains($__adHost, 'localhost') || str_contains($__adHost, '127.0.0.1');
$__adIndexable = (($GLOBALS['robotsMeta'] ?? 'index, follow') === 'index, follow');

if (!empty($__adClient) && !empty($__adSlot) && !$__adIsLocal && $__adIndexable):
    $__adFormat = htmlspecialchars((string) ($adFormat ?? 'auto'), ENT_QUOTES, 'UTF-8');
    $__adMinHeight = htmlspecialchars((string) ($adMinHeight ?? '100px'), ENT_QUOTES, 'UTF-8');
    $__adLabel = htmlspecialchars((string) ($adLabel ?? 'Advertisement'), ENT_QUOTES, 'UTF-8');
?>
<div class="mwalimu-ad-slot" style="margin: 1.5rem auto; text-align: center; min-height: <?= $__adMinHeight ?>;">
    <div style="font-size: 0.68rem; text-transform: uppercase; letter-spacing: 0.06em; color: #94a3b8; margin-bottom: 6px; font-weight: 600;">
        <?= $__adLabel ?>
    </div>
    <ins class="adsbygoogle"
         style="display:block"
         data-ad-client="<?= htmlspecialchars($__adClient, ENT_QUOTES, 'UTF-8') ?>"
         data-ad-slot="<?= htmlspecialchars($__adSlot, ENT_QUOTES, 'UTF-8') ?>"
         data-ad-format="<?= $__adFormat ?>"
         data-full-width-responsive="true"></ins>
    <script>
        (adsbygoogle = window.adsbygoogle || []).push({});
    </script>
</div>
<?php
endif;
unset($adSlot, $adFormat, $adMinHeight, $adLabel, $__adClient, $__adSlot, $__adHost, $__adIsLocal, $__adIndexable, $__adFormat, $__adMinHeight, $__adLabel);
