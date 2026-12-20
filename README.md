# ShareDock

A zero-framework, zero-database **PHP 8.2+** file-sharing web app combining two transfer modes in one Apple-inspired interface:

- **Mode A — Device-to-Device Radar (WebRTC P2P + Server Relay Fallback):** Every open device appears as a pin on an interactive radar. Tap a peer to send files directly over `RTCDataChannel` (16 KB chunks with backpressure). If WebRTC ICE cannot connect within 8 seconds, ShareDock automatically falls back to chunked server relay (`relay.php`) and auto-deletes relayed files after download or 10 minutes.
- **Mode B — Link & QR Sharing:** Upload files to generate an instant shareable link (`view.php?c=CODE`) and client-side QR code. Works across different networks or when the receiver is offline.

---

## Requirements

- **PHP 8.2+** (`json`, `fileinfo` optional, `zip` / `ZipArchive` optional for ZIP bundle downloads; falls back to sequential downloads if unavailable)
- Apache (`.htaccess` included) or Nginx
- **HTTPS** in production (required by iOS Safari & Android Chrome for `crypto.randomUUID` / `getRandomValues`, `navigator.clipboard`, `WakeLock`, and WebRTC on non-localhost origins)

---

## Setup & Deployment (Shared Hosting Ready)

1. **Upload files** to your web root or subdirectory (e.g., `public_html/` or `public_html/sharedock/`).
2. **Set writable directory permissions** (`0755` or `0775` owned by the web server user):
   ```bash
   chmod 755 data uploads relay
   chmod 644 data/peers.json data/shares.json
   ```
   Ensure the web server (`www-data`, `nobody`, or cPanel user) can write to `data/`, `uploads/`, and `relay/`.
3. **Update secrets & limits in `config.php`:**
   - Change `SHAREDOCK_CRON_SECRET` (or set the `SHAREDOCK_CRON_SECRET` environment variable) before exposing `cleanup.php`.
   - Adjust `SHAREDOCK_MAX_FILE_SIZE` (default `200 MB`), `SHAREDOCK_MAX_RELAY_SESSION_SIZE` (default `100 MB`), and `SHAREDOCK_SHARE_EXPIRY_HOURS` (default `24`).
4. **Configure PHP `.ini` directives** (via cPanel MultiPHP INI Editor, `php.ini`, or `.user.ini`):
   ```ini
   upload_max_filesize = 200M
   post_max_size = 210M
   max_execution_time = 300
   max_input_time = 300
   max_file_uploads = 50
   memory_limit = 256M
   ```
   > **Note:** `post_max_size` should be slightly larger than `upload_max_filesize` (or the largest multi-file batch you plan to upload in Mode B). Mode A relay splits files into 1 MB chunks, so it works even on stricter `post_max_size` limits (e.g., `16M`–`32M`).
5. **Configure Cron Cleanup (`cleanup.php`):**
   - **CLI Cron (recommended, every 5 minutes):**
     ```cron
     */5 * * * * /usr/bin/php /path/to/sharedock/cleanup.php >/dev/null 2>&1
     ```
   - **HTTP Cron (if shell cron is unavailable):**
     ```cron
     */5 * * * * curl -fsS "https://your-domain.com/cleanup.php?key=YOUR_CRON_SECRET" >/dev/null 2>&1
     ```
   *(ShareDock also performs lightweight passive cleanup automatically every ~2 minutes during normal traffic.)*

---

## Shared-Hosting Notes

- **Long-Polling Default (`poll.php`):** Uses `poll.php` (25s wait) by default because most shared hosts (Apache/LiteSpeed/cPanel) work reliably with long-polling without buffering issues.
- **Session Lock Release:** `sd_init_session(true)` immediately calls `session_write_close()` after validating CSRF so long-polling never blocks `register.php`, `signal.php`, or `upload.php`.
- **Optional SSE (`sse.php`):** Users can toggle between `Long-Poll` and `SSE` in the header. If the host buffers or drops `EventSource` connections, `app.js` automatically falls back to `poll.php`.
- **Relay & Public Access:** Mode A relay (`relay.php`) requires both sender and receiver to reach the same server URL over HTTPS.
- **Nginx Users:** `.htaccess` files are ignored by Nginx. Add equivalent location blocks in your Nginx server config to deny `/data/`, disable PHP execution in `/uploads/` and `/relay/`, and set `fastcgi_buffering off;` for `sse.php`.

---

## Architecture Notes

- **WebRTC Signaling & 8s Relay Fallback:** `signal.php` queues `transfer-request`, `transfer-accept`, `transfer-decline`, `webrtc-offer`, `webrtc-answer`, and `webrtc-ice` events in `flock()`-protected `data/signals.json`. After `transfer-accept`, the sender starts an 8-second watchdog; if the `RTCDataChannel` does not open (e.g., symmetric NAT / cellular firewall without TURN), the sender closes the `RTCPeerConnection`, uploads 1 MB chunks to `relay.php`, and notifies the receiver via `relay-ready`.
- **Chunk Backpressure:** DataChannel sends 16 KB `ArrayBuffer` slices and pauses whenever `dc.bufferedAmount > 262144` bytes until `bufferedamountlow` fires, preventing memory spikes on mobile Safari/Chrome.
- **Mobile Background Tab Recovery:** When a user returns to a backgrounded mobile tab, `visibilitychange` triggers an immediate `register.php` heartbeat and `poll.php` refresh.

---

## Cross-Device Test Checklist

Test each path before going live:

### Mode A — Direct Radar (WebRTC P2P & Relay Fallback)
- [ ] **iPhone (Safari) → PC (Chrome/Edge):** Same Wi-Fi P2P transfer (small & >50 MB file), verify Accept/Decline modal, progress %, and automatic download.
- [ ] **Android (Chrome) → PC:** Same Wi-Fi P2P transfer with multiple files.
- [ ] **PC → iPhone (Safari):** Verify iOS Safari downloads cleanly (`<a download>` fallback) and respects Wake Lock / foreground warning toast.
- [ ] **PC → Android (Chrome):** Verify multi-file P2P transfer and filename preservation.
- [ ] **iPhone → Android (P2P):** Same Wi-Fi direct transfer; verify animated beam line and completion checkmark.
- [ ] **Relay Fallback Path (Each Pair on Different Networks / Mobile Cellular):** Put one device on 4G/5G and the other behind strict NAT/VPN. Verify 8s ICE timeout triggers `"Switching to Server Relay"`, uploads chunks to `relay.php`, receiver downloads automatically, and `relay/{session}/` is deleted immediately afterward.
- [ ] **Decline & 60s Timeout:** Decline a transfer and verify sender is notified; let a request sit 60s and verify auto-decline.
- [ ] **Executable Blocking:** Attempt to send `.php` or `.sh` — verify blocked client-side and server-side.

### Mode B — Link & QR Sharing
- [ ] **iPhone → PC / Android:** Upload image/video from iPhone Photos/Files, scan generated QR with Android camera, open `view.php?c=...`, download individual file and Download All (ZIP).
- [ ] **Android → iPhone:** Upload multiple files from Android, scan QR with iPhone Camera app, verify Safari opens `view.php?c=...` and downloads cleanly.
- [ ] **PC → iPhone & Android:** Drag-and-drop batch onto Mode B dropzone, verify upload progress bar, Copy Link `"Copied!"` animation, Save QR PNG, and Revoke (`Delete`) button.
- [ ] **Server Limit Handling:** Test uploading a file larger than PHP `post_max_size` and verify friendly error message appears.
- [ ] **Languages & Dark Mode:** Switch `ID` / `EN` / `ZH` on both `index.php` and `view.php`; verify dark mode rendering (`prefers-color-scheme: dark`).
