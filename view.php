<?php
/**
 * ShareDock Mode B Share View Page (?c=CODE)
 *
 * Displays shared files with type icons, individual download links,
 * Download All as ZIP (or sequential fallback when ZipArchive is unavailable),
 * and a scannable QR code for the share URL.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$lang = sd_resolve_lang();
$t = sd_load_translations($lang);
sd_init_session(true);

$code = trim((string) ($_GET['c'] ?? ''));
$share = null;

if (sd_validate_token_id($code, 4, 32)) {
    $sharesFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'shares.json';
    $data = sd_json_read($sharesFile, ['shares' => []]);
    $candidate = $data['shares'][$code] ?? null;
    if (is_array($candidate) && time() < (int) ($candidate['expiresAt'] ?? 0)) {
        $share = $candidate;
    }
}

$zipAvailable = class_exists('ZipArchive');
$shareUrl = sd_base_url() . '/view.php?c=' . rawurlencode($code);

/**
 * Return inline SF-style SVG icon based on file extension/MIME.
 */
function sd_file_icon_svg(string $name, string $mime): string
{
    $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    if (str_starts_with($mime, 'image/') || in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'svg'], true)) {
        return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>';
    }
    if (str_starts_with($mime, 'video/') || in_array($ext, ['mp4', 'mov', 'mkv', 'webm', 'avi'], true)) {
        return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2"/></svg>';
    }
    if (str_starts_with($mime, 'audio/') || in_array($ext, ['mp3', 'wav', 'aac', 'm4a', 'flac', 'ogg'], true)) {
        return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>';
    }
    if (in_array($ext, ['zip', 'rar', '7z', 'tar', 'gz'], true)) {
        return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8v13H3V8"/><path d="M1 3h22v5H1z"/><path d="M10 12h4"/></svg>';
    }
    return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>';
}
?>
<!DOCTYPE html>
<html lang="<?= sd_h($lang) ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#f5f5f7" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#000000" media="(prefers-color-scheme: dark)">
  <title><?= sd_h($t['view_title']) ?> — <?= sd_h($t['app_name']) ?></title>
  <link rel="stylesheet" href="assets/css/style.css?v=<?= (string) filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body>
  <header class="sd-header">
    <div class="sd-header-inner">
      <a class="sd-brand" href="index.php">
        <span class="sd-brand-mark" aria-hidden="true">
          <svg width="36" height="36" viewBox="0 0 40 40" fill="none" aria-hidden="true">
            <defs>
              <linearGradient id="dockGradient" x1="5" y1="4" x2="35" y2="36" gradientUnits="userSpaceOnUse">
                <stop stop-color="#0071e3"/><stop offset="1" stop-color="#64d2ff"/>
              </linearGradient>
              <linearGradient id="dockHighlight" x1="12" y1="4" x2="30" y2="25" gradientUnits="userSpaceOnUse">
                <stop stop-color="#fff" stop-opacity=".8"/><stop offset="1" stop-color="#fff" stop-opacity="0"/>
              </linearGradient>
            </defs>
            <rect x="4" y="6" width="23" height="26" rx="7" fill="url(#dockGradient)" opacity=".74"/>
            <rect x="13" y="4" width="23" height="26" rx="7" fill="url(#dockGradient)"/>
            <path d="M14 5.5c1-.9 2.2-1.5 3.8-1.5h11.4a6 6 0 0 1 6 6v11" stroke="url(#dockHighlight)" stroke-width="2" stroke-linecap="round"/>
            <path d="M19 17h9m-4.5-4.5L28 17l-4.5 4.5" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
          </svg>
        </span>
        <span class="sd-brand-text">
          <span class="sd-brand-name"><?= sd_h($t['app_name']) ?></span>
          <span class="sd-brand-sub"><?= sd_h($t['tagline']) ?></span>
        </span>
      </a>

      <div class="sd-header-actions">
        <a class="sd-pill" href="index.php" style="text-decoration:none;"><?= sd_h($t['back_home']) ?></a>
        <div class="sd-select-wrap">
          <label for="langSwitcherView" class="sr-only"><?= sd_h($t['lang_label']) ?></label>
          <select id="langSwitcherView" class="sd-lang-select" aria-label="<?= sd_h($t['lang_label']) ?>">
            <option value="id" <?= $lang === 'id' ? 'selected' : '' ?>>ID</option>
            <option value="en" <?= $lang === 'en' ? 'selected' : '' ?>>EN</option>
            <option value="zh" <?= $lang === 'zh' ? 'selected' : '' ?>>中文</option>
          </select>
          <svg class="sd-select-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <polyline points="6 9 12 15 18 9"/>
          </svg>
        </div>
      </div>
    </div>
  </header>

  <main class="sd-view-wrap">
    <?php if ($share === null): ?>
      <section class="sd-card sd-view-card" style="text-align:center;align-items:center;padding:40px 24px;">
        <div class="sd-type-icon" style="width:58px;height:58px;border-radius:16px;" aria-hidden="true">
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="10"/>
            <line x1="15" y1="9" x2="9" y2="15"/>
            <line x1="9" y1="9" x2="15" y2="15"/>
          </svg>
        </div>
        <h1 class="sd-h1"><?= sd_h($t['share_not_found_title']) ?></h1>
        <p class="sd-subtitle"><?= sd_h(str_replace('{hours}', (string) SHAREDOCK_SHARE_EXPIRY_HOURS, $t['share_not_found_desc'])) ?></p>
        <a class="sd-btn sd-btn-primary" href="index.php"><?= sd_h($t['back_home']) ?></a>
      </section>
    <?php else: ?>
      <?php
        $files = is_array($share['files'] ?? null) ? $share['files'] : [];
        $totalSize = (int) ($share['totalSize'] ?? 0);
        $expiresStr = date('Y-m-d H:i', (int) ($share['expiresAt'] ?? time()));
        $countLabel = str_replace('{n}', (string) count($files), $t['files_count']);
      ?>
      <section class="sd-card sd-view-card">
        <div class="sd-section-head">
          <div>
            <span class="sd-badge"><?= sd_h(str_replace('{code}', $code, $t['view_subtitle'])) ?></span>
            <h1 class="sd-h1"><?= sd_h($t['view_title']) ?></h1>
            <p class="sd-subtitle"><?= sd_h($countLabel) ?> · <?= sd_h(sd_format_bytes($totalSize)) ?></p>
            <span class="sd-expiry-pill"><?= sd_h(str_replace('{time}', $expiresStr, $t['expires_in'])) ?></span>
          </div>

          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <?php if (count($files) > 1): ?>
              <?php if ($zipAvailable): ?>
                <a class="sd-btn sd-btn-primary" href="download_all.php?c=<?= rawurlencode($code) ?>">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                    <polyline points="7 10 12 15 17 10"/>
                    <line x1="12" y1="15" x2="12" y2="3"/>
                  </svg>
                  <span><?= sd_h($t['download_all_zip']) ?></span>
                </a>
              <?php else: ?>
                <button type="button" class="sd-btn sd-btn-primary" id="seqDownloadAllBtn">
                  <span><?= sd_h($t['download_all_seq']) ?></span>
                </button>
              <?php endif; ?>
            <?php endif; ?>

            <button type="button" class="sd-btn sd-btn-secondary sd-copy-btn btn-copy" id="viewCopyBtn" data-action="copy" data-copy-label="<?= sd_h($t['copy_link']) ?>" data-url="<?= sd_h($shareUrl) ?>">
              <span><?= sd_h($t['copy_link']) ?></span>
            </button>
          </div>
        </div>

        <div class="sd-view-files">
          <?php foreach ($files as $file): ?>
            <?php
              $fid = (string) ($file['id'] ?? '');
              $fname = (string) ($file['name'] ?? 'file');
              $fsize = (int) ($file['size'] ?? 0);
              $fmime = (string) ($file['mime'] ?? 'application/octet-stream');
              $dlHref = 'download.php?c=' . rawurlencode($code) . '&f=' . rawurlencode($fid);
            ?>
            <div class="sd-view-file-item">
              <div class="sd-view-file-left">
                <div class="sd-type-icon" aria-hidden="true">
                  <?= sd_file_icon_svg($fname, $fmime) ?>
                </div>
                <div class="sd-file-info">
                  <div class="sd-file-name"><?= sd_h($fname) ?></div>
                  <div class="sd-file-size"><?= sd_h(sd_format_bytes($fsize)) ?></div>
                </div>
              </div>
              <a class="sd-btn sd-btn-primary sd-dl-link" href="<?= sd_h($dlHref) ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                  <polyline points="7 10 12 15 17 10"/>
                  <line x1="12" y1="15" x2="12" y2="3"/>
                </svg>
                <span><?= sd_h($t['download_file']) ?></span>
              </a>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="sd-share-result">
          <div class="sd-qr-box">
            <div class="sd-qr-frame">
              <canvas id="viewQrCanvas" width="176" height="176" data-url="<?= sd_h($shareUrl) ?>" aria-label="QR Code"></canvas>
            </div>
            <span class="sd-qr-caption"><?= sd_h($t['scan_qr_hint']) ?></span>
          </div>
          <div class="sd-share-details">
            <strong><?= sd_h($t['show_qr']) ?></strong>
            <input type="text" class="sd-url-input" readonly value="<?= sd_h($shareUrl) ?>" aria-label="Share URL">
          </div>
        </div>
      </section>
    <?php endif; ?>
  </main>

  <div id="sd-toast-root" aria-live="polite" aria-atomic="true"></div>
  <script>
    window.I18N = <?= json_encode($t, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    window.SHAREDOCK_VIEW_ONLY = true;
  </script>
  <script src="assets/js/app.js?v=<?= (string) filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>
