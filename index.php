<?php
/**
 * ShareDock Main Application Shell
 *
 * Combines nearby device sharing with link and QR code sharing.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$lang = sd_resolve_lang();
$t = sd_load_translations($lang);
$csrfToken = sd_init_session(true);
$uploadFileLimit = SHAREDOCK_MAX_FILE_SIZE;
$phpUploadLimit = sd_parse_ini_bytes((string) ini_get('upload_max_filesize'));
if ($phpUploadLimit > 0) {
    $uploadFileLimit = min($uploadFileLimit, $phpUploadLimit);
}
$phpPostLimit = sd_parse_ini_bytes((string) ini_get('post_max_size'));

$clientConfig = [
    'csrfToken' => $csrfToken,
    'lang' => $lang,
    'iceServers' => SHAREDOCK_ICE_SERVERS,
    'iceTimeoutMs' => SHAREDOCK_ICE_TIMEOUT_MS,
    'maxFileSize' => $uploadFileLimit,
    'postMaxBytes' => $phpPostLimit,
    'maxRelaySessionSize' => SHAREDOCK_MAX_RELAY_SESSION_SIZE,
    'maxRelayChunkSize' => 1024 * 1024, // 1 MB per relay chunk POST
    'largeFileWarningBytes' => SHAREDOCK_LARGE_FILE_WARNING_BYTES,
    'shareExpiryHours' => SHAREDOCK_SHARE_EXPIRY_HOURS,
    'defaultTransport' => SHAREDOCK_DEFAULT_TRANSPORT,
    'blockedExtensions' => SHAREDOCK_BLOCKED_EXTENSIONS,
    'baseUrl' => sd_base_url(),
];

$subtitleLinkQr = str_replace('{hours}', (string) SHAREDOCK_SHARE_EXPIRY_HOURS, $t['linkqr_subtitle']);
$limitsLabel = str_replace(
    ['{max}', '{hours}'],
    [sd_format_bytes($uploadFileLimit), (string) SHAREDOCK_SHARE_EXPIRY_HOURS],
    $t['linkqr_limits']
);
?>
<!DOCTYPE html>
<html lang="<?= sd_h($lang) ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#f5f5f7" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#000000" media="(prefers-color-scheme: dark)">
  <title><?= sd_h($t['app_name']) ?> - <?= sd_h($t['tagline']) ?></title>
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
        <button type="button" class="sd-pill sd-transport-btn" id="transportToggleBtn" title="<?= sd_h($t['transport_hint']) ?>">
          <span class="sd-live-dot" aria-hidden="true"></span>
          <span id="transportLabel"><?= sd_h($t['live_label']) ?></span>
        </button>
        <div class="sd-select-wrap">
          <label for="langSwitcher" class="sr-only"><?= sd_h($t['lang_label']) ?></label>
          <select id="langSwitcher" class="sd-lang-select" aria-label="<?= sd_h($t['lang_label']) ?>">
            <option value="id" <?= $lang === 'id' ? 'selected' : '' ?>>ID</option>
            <option value="en" <?= $lang === 'en' ? 'selected' : '' ?>>EN</option>
            <option value="zh" <?= $lang === 'zh' ? 'selected' : '' ?>>中文</option>
          </select>
          <svg class="sd-select-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <polyline points="6 9 12 15 18 9"/>
          </svg>
        </div>
        <button type="button" class="sd-pill sd-header-menu" id="headerMenuBtn" aria-expanded="false" aria-controls="headerDetails" aria-label="<?= sd_h($t['header_menu']) ?>">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
            <path d="M4 7h16M4 12h16M4 17h16"/>
          </svg>
        </button>
      </div>

      <div class="sd-header-details" id="headerDetails">
        <div class="sd-pill" id="onlineCountPill" aria-live="polite">
          <span class="sd-pill-dot" aria-hidden="true"></span>
          <span id="onlineCountText"><?= sd_h(str_replace('{n}', '1', $t['online_count'])) ?></span>
        </div>

        <button type="button" class="sd-pill btn-rename-device" id="renameDeviceBtn" aria-label="<?= sd_h($t['rename_device']) ?>">
          <span class="sd-header-device-icon" id="headerDeviceIcon" aria-hidden="true"></span>
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M12 20h9"/>
            <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/>
          </svg>
          <span id="headerDeviceName">...</span>
        </button>
      </div>
    </div>
  </header>

  <div id="sd-toast-root" aria-live="polite" aria-atomic="true"></div>

  <main class="sd-main">
    <!-- ================================================================
         MODE A: Device-to-Device Radar & Send Panel
         ================================================================ -->
    <section aria-labelledby="radarHeading">
      <div class="sd-radar-layout" id="radarLayout">
        <div class="sd-card sd-radar-card">
          <div class="sd-section-head">
            <div>
              <span class="sd-badge"><?= sd_h($t['mode_a_badge']) ?></span>
              <h1 class="sd-h1" id="radarHeading"><?= sd_h($t['radar_title']) ?></h1>
              <p class="sd-subtitle"><?= sd_h($t['radar_subtitle']) ?></p>
            </div>
          </div>

          <div class="sd-radar-stage" id="radarStage">
            <div class="sd-radar-rings" aria-hidden="true">
              <div class="sd-ring sd-ring--3"></div>
              <div class="sd-ring sd-ring--4"></div>
              <div class="sd-ring sd-ring--2"></div>
              <div class="sd-ring sd-ring--1"></div>
              <div class="sd-ring-pulse"></div>
              <div class="sd-ring-pulse sd-ring-pulse--delay"></div>
            </div>

            <svg class="sd-beam-layer" id="beamLayer" aria-hidden="true"></svg>

            <button type="button" class="sd-self-node" id="selfNode" title="<?= sd_h($t['rename_device']) ?>">
              <span class="sd-self-avatar" id="selfAvatar"></span>
              <span class="sd-node-label">
                <span class="sd-you-chip"><?= sd_h($t['you_label']) ?></span>
                <span id="selfDeviceName">...</span>
              </span>
            </button>

            <div class="sd-peers-layer" id="peersLayer" aria-live="polite"></div>

            <div class="sd-radar-empty" id="radarEmpty">
              <?= sd_h($t['empty_radar']) ?>
            </div>
          </div>
        </div>

        <!-- Send Panel (Bottom Sheet on Mobile, Side Panel on Desktop) -->
        <div id="sheet-root" class="sd-sheet-root">
        <aside class="sd-send-panel sd-sheet" id="sendPanel" data-sheet="send" aria-label="<?= sd_h($t['send_btn']) ?>" aria-hidden="true">
          <div class="sd-sheet-handle" aria-hidden="true"></div>
          <div class="sd-panel-header">
            <div class="sd-panel-peer">
              <div class="sd-panel-avatar" id="sendPeerAvatar" aria-hidden="true"></div>
              <div>
                <h2 class="sd-panel-title" id="sendPanelTitle"><?= sd_h($t['send_to']) ?></h2>
                <div class="sd-panel-sub" id="sendPanelSub"><?= sd_h($t['channel_p2p']) ?></div>
              </div>
            </div>
            <button type="button" class="sd-icon-btn" id="closeSendPanelBtn" aria-label="<?= sd_h($t['close']) ?>">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="18" y1="6" x2="6" y2="18"/>
                <line x1="6" y1="6" x2="18" y2="18"/>
              </svg>
            </button>
          </div>

          <div class="sd-dropzone" id="p2pDropzone" role="button" tabindex="0" aria-label="<?= sd_h($t['choose_files']) ?>">
            <input type="file" id="p2pFileInput" class="sr-only" multiple>
            <div class="sd-dropzone-icon" aria-hidden="true">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                <polyline points="17 8 12 3 7 8"/>
                <line x1="12" y1="3" x2="12" y2="15"/>
              </svg>
            </div>
            <div class="sd-dropzone-title"><?= sd_h($t['drop_files_here']) ?></div>
            <div class="sd-dropzone-meta"><?= sd_h($t['multiple_supported']) ?></div>
          </div>

          <div class="sd-file-list" id="p2pFileList" hidden></div>

          <div class="sd-progress-top" id="p2pSummaryRow" hidden>
            <span id="p2pSummaryText"></span>
            <button type="button" class="sd-file-remove" id="p2pClearBtn" style="width:auto;padding:0 10px;font-size:0.78rem;"><?= sd_h($t['clear_files']) ?></button>
          </div>

          <div class="sd-banner-warn" id="p2pLargeWarning" hidden>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M12 3 2.8 19a1.2 1.2 0 0 0 1 1.8h16.4a1.2 1.2 0 0 0 1-1.8L12 3Z"/>
              <path d="M12 9v4M12 17h.01"/>
            </svg>
            <span><?= sd_h($t['large_file_warning']) ?></span>
          </div>

          <div class="sd-banner-warn" id="p2pMobileWarning" hidden>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <circle cx="12" cy="12" r="10"/>
              <path d="M12 11v5M12 8h.01"/>
            </svg>
            <span><?= sd_h($t['mobile_tab_warning']) ?></span>
          </div>

          <div class="sd-progress-wrap" id="p2pProgressWrap" hidden aria-live="polite">
            <div class="sd-progress-top">
              <span id="p2pStatusText"></span>
              <span id="p2pPercentText">0%</span>
            </div>
            <div class="sd-progress-bar">
              <div class="sd-progress-fill" id="p2pProgressFill"></div>
            </div>
            <div class="sd-progress-meta">
              <span id="p2pBytesText">0 B / 0 B</span>
              <span id="p2pChannelTag"><?= sd_h($t['channel_p2p']) ?></span>
            </div>
            <div class="sd-complete-burst" id="p2pCompleteBurst" hidden>
              <div class="sd-check-circle" aria-hidden="true">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                  <polyline points="20 6 9 17 4 12"/>
                </svg>
              </div>
              <strong><?= sd_h($t['status_complete']) ?></strong>
            </div>
            <button type="button" class="sd-btn sd-btn-danger sd-btn-block" id="p2pCancelBtn"><?= sd_h($t['cancel']) ?></button>
          </div>

          <button type="button" class="sd-btn sd-btn-primary sd-btn-block" id="p2pSendBtn" disabled>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <line x1="22" y1="2" x2="11" y2="13"/>
              <polygon points="22 2 15 22 11 13 2 9 22 2"/>
            </svg>
            <span><?= sd_h($t['send_btn']) ?></span>
          </button>
        </aside>
        </div>
      </div>
    </section>

    <!-- ================================================================
         MODE B: Link & QR Sharing Card
         ================================================================ -->
    <section aria-labelledby="linkQrHeading">
      <div class="sd-card sd-linkqr-card">
        <div class="sd-section-head">
          <div>
            <span class="sd-badge"><?= sd_h($t['mode_b_badge']) ?></span>
            <h2 class="sd-h2" id="linkQrHeading"><?= sd_h($t['linkqr_title']) ?></h2>
            <p class="sd-subtitle"><?= sd_h($subtitleLinkQr) ?></p>
          </div>
        </div>

        <div class="sd-linkqr-grid" id="linkQrGrid">
          <form class="sd-upload-column" id="upload-form">
            <div class="sd-dropzone sd-dropzone--upload" id="dropzone" role="button" tabindex="0" aria-label="<?= sd_h($t['linkqr_drop_title']) ?>">
              <input type="file" id="file-input" class="sr-only" multiple>
              <div class="sd-dropzone-icon" aria-hidden="true">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M12 16V4m0 0L7 9m5-5 5 5"/>
                  <path d="M5 14v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4"/>
                </svg>
              </div>
              <div class="sd-dropzone-title"><?= sd_h($t['linkqr_drop_title']) ?></div>
              <div class="sd-dropzone-meta"><?= sd_h($limitsLabel) ?></div>
            </div>

            <div class="sd-file-list" id="file-queue" hidden></div>

            <div class="sd-progress-wrap" id="modeBUploadWrap" hidden aria-live="polite">
              <div class="sd-progress-top">
                <span id="modeBUploadStatus"><?= sd_h(str_replace('{pct}', '0', $t['uploading_pct'])) ?></span>
                <span id="modeBUploadPct">0%</span>
              </div>
              <div class="sd-progress-bar">
                <div class="sd-progress-fill" id="modeBUploadFill"></div>
              </div>
            </div>

            <button type="submit" class="sd-btn sd-btn-primary" id="btn-create-link" disabled>
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/>
                <path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>
              </svg>
              <span><?= sd_h($t['upload_btn']) ?></span>
            </button>
          </form>

          <!-- Generated Share URL + QR Card -->
          <div class="sd-share-result" id="share-result" hidden aria-live="polite">
            <div class="sd-qr-box">
              <div class="sd-qr-frame" id="qr-container">
                <canvas id="modeBQrCanvas" width="176" height="176" aria-label="QR Code"></canvas>
              </div>
              <span class="sd-qr-caption"><?= sd_h($t['scan_qr_hint']) ?></span>
            </div>

            <div class="sd-share-details">
              <div>
                <strong style="font-size:1rem;"><?= sd_h($t['share_ready']) ?></strong>
                <div class="sd-panel-sub" id="modeBExpiresText"></div>
              </div>

              <div class="sd-url-row">
                <input type="text" class="sd-url-input" id="share-url" readonly aria-label="Share URL">
                <button type="button" class="sd-btn sd-btn-primary sd-copy-btn btn-copy" id="btn-copy" data-action="copy">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="9" y="9" width="13" height="13" rx="2" ry="2"/>
                    <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
                  </svg>
                  <span id="modeBCopyLabel"><?= sd_h($t['copy_link']) ?></span>
                </button>
              </div>

              <div class="sd-share-actions">
                <a class="sd-btn sd-btn-secondary btn-open" id="btn-open" data-action="open" href="#" target="_blank" rel="noopener">
                  <span><?= sd_h($t['open_share']) ?></span>
                </a>
                <button type="button" class="sd-btn sd-btn-secondary" id="btn-save-qr">
                  <span><?= sd_h($t['download_qr']) ?></span>
                </button>
                <button type="button" class="sd-btn sd-btn-secondary" id="modeBNativeShareBtn" hidden>
                  <span><?= sd_h($t['native_share']) ?></span>
                </button>
                <button type="button" class="sd-btn sd-btn-danger btn-delete" id="btn-delete-share" data-action="delete">
                  <span><?= sd_h($t['delete_share']) ?></span>
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <section class="sd-active-shares-section" aria-labelledby="activeSharesHeading">
      <div class="sd-section-head sd-active-shares-head">
        <div>
          <span class="sd-badge"><?= sd_h($t['active_shares_badge']) ?></span>
          <h2 class="sd-h2" id="activeSharesHeading"><?= sd_h($t['active_shares_title']) ?></h2>
        </div>
      </div>
      <div class="sd-card sd-active-shares" id="active-links-list" aria-live="polite">
        <p class="sd-active-shares-empty" id="activeSharesEmpty"><?= sd_h($t['active_shares_empty']) ?></p>
      </div>
    </section>
  </main>

  <div id="sd-backdrop" class="sheet-overlay" aria-hidden="true"></div>

  <!-- ================================================================
       Incoming Mode A Transfer Modal (Receiver)
       ================================================================ -->
  <div id="modal-root">
  <div class="sd-modal-overlay modal" id="incomingModal" data-sheet="incoming" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="incomingModalTitle">
    <div class="sd-modal sd-modal--fullscreen-mobile">
      <div style="display:flex;flex-direction:column;gap:14px;">
        <div class="sd-panel-header">
          <div class="sd-panel-peer">
            <div class="sd-panel-avatar" id="incomingSenderAvatar" aria-hidden="true"></div>
            <div>
              <h2 class="sd-panel-title" id="incomingModalTitle"><?= sd_h($t['incoming_title']) ?></h2>
              <div class="sd-panel-sub" id="incomingSummary"></div>
            </div>
          </div>
        </div>

        <div class="sd-file-list" id="incomingFileList"></div>

        <div class="sd-banner-warn" id="incomingLargeWarning" hidden>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M12 3 2.8 19a1.2 1.2 0 0 0 1 1.8h16.4a1.2 1.2 0 0 0 1-1.8L12 3Z"/>
            <path d="M12 9v4M12 17h.01"/>
          </svg>
          <span><?= sd_h($t['large_file_warning']) ?></span>
        </div>

        <div class="sd-banner-warn" id="incomingMobileWarning" hidden>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="12" cy="12" r="10"/>
            <path d="M12 11v5M12 8h.01"/>
          </svg>
          <span><?= sd_h($t['mobile_tab_warning']) ?></span>
        </div>

        <div id="incomingCountdownWrap" class="sd-panel-sub" style="text-align:center;">
          <span id="incomingCountdown"></span> · <span><?= sd_h($t['save_files_hint']) ?></span>
        </div>

        <div class="sd-progress-wrap" id="incomingProgressWrap" hidden aria-live="polite">
          <div class="sd-progress-top">
            <span id="incomingStatusText"></span>
            <span id="incomingPercentText">0%</span>
          </div>
          <div class="sd-progress-bar">
            <div class="sd-progress-fill" id="incomingProgressFill"></div>
          </div>
          <div class="sd-progress-meta">
            <span id="incomingBytesText">0 B / 0 B</span>
            <span id="incomingChannelTag"><?= sd_h($t['channel_p2p']) ?></span>
          </div>
          <div class="sd-complete-burst" id="incomingCompleteBurst" hidden>
            <div class="sd-check-circle" aria-hidden="true">
              <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="20 6 9 17 4 12"/>
              </svg>
            </div>
            <strong><?= sd_h($t['status_complete']) ?></strong>
          </div>
        </div>
      </div>

      <div class="sd-modal-actions" id="incomingActionRow">
        <button type="button" class="sd-btn sd-btn-danger" id="declineTransferBtn"><?= sd_h($t['decline']) ?></button>
        <button type="button" class="sd-btn sd-btn-primary" id="acceptTransferBtn"><?= sd_h($t['accept']) ?></button>
      </div>

      <button type="button" class="sd-btn sd-btn-secondary sd-btn-block" id="incomingCloseBtn" hidden><?= sd_h($t['close']) ?></button>
    </div>
  </div>

  <!-- ================================================================
       Rename Device Modal
       ================================================================ -->
  <div class="sd-modal-overlay modal" id="renameModal" data-sheet="rename" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="renameModalTitle">
    <form class="sd-modal" id="renameForm">
      <h2 class="sd-panel-title" id="renameModalTitle"><?= sd_h($t['rename_prompt_title']) ?></h2>
      <input type="text" class="sd-input" id="renameInput" maxlength="40" placeholder="<?= sd_h($t['rename_placeholder']) ?>" required>
      <div class="sd-modal-actions">
        <button type="button" class="sd-btn sd-btn-secondary" id="renameCancelBtn"><?= sd_h($t['cancel']) ?></button>
        <button type="submit" class="sd-btn sd-btn-primary"><?= sd_h($t['save']) ?></button>
      </div>
      </div>
    </form>
  </div>

  <footer class="sd-footer">
    <p>&copy; 2026 Fahmi Wulidan. All Rights Reserved.</p>
  </footer>

  <script>
    window.SHAREDOCK_CONFIG = <?= json_encode($clientConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    window.I18N = <?= json_encode($t, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
  </script>
  <script src="assets/js/app.js?v=<?= (string) filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>

