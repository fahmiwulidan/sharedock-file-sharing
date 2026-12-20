/**
 * ShareDock Frontend Engine (Vanilla JS — No Build Step)
 *
 * Handles:
 *  - Mode A: Peer registration, heartbeat, long-polling (with optional SSE + fallback),
 *    radar layout/animations, WebRTC DataChannel P2P 16KB chunked transfer with
 *    backpressure, 8s ICE timeout -> chunked Server Relay fallback, Wake Lock.
 *  - Mode B: Drag-drop/click upload with XHR progress, persistent share card,
 *    pure-JS ISO/IEC 18004 QR encoder, copy-to-clipboard, native Web Share.
 */

(() => {
  'use strict';

  const T = window.I18N || {};
  const CFG = window.SHAREDOCK_CONFIG || {};
  const IS_VIEW_ONLY = Boolean(window.SHAREDOCK_VIEW_ONLY);
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const setClass = (el, cls, force) => {
    if (el && el.classList) el.classList.toggle(cls, force);
  };
  const icon = (name) => {
    const paths = {
      check: '<path d="m5 12 4 4L19 6"/>',
      warning: '<path d="M12 3 2.8 19a1.2 1.2 0 0 0 1 1.8h16.4a1.2 1.2 0 0 0 1-1.8L12 3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
      info: '<circle cx="12" cy="12" r="10"/><path d="M12 11v5"/><path d="M12 8h.01"/>',
      file: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/>',
    };
    return `<svg class="sd-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths[name] || paths.info}</svg>`;
  };

  // =========================================================================
  // 1. Minimal Pure-JS QR Code Encoder (ISO/IEC 18004, Byte Mode, EC Level M)
  // =========================================================================
  // Supports Version 1..10 (up to 213 UTF-8 bytes), sufficient for all share URLs.
  const QR = (() => {
    const EXP = new Uint8Array(512);
    const LOG = new Uint8Array(256);
    {
      let x = 1;
      for (let i = 0; i < 255; i++) {
        EXP[i] = x;
        LOG[x] = i;
        x <<= 1;
        if (x & 0x100) x ^= 0x11d;
      }
      for (let i = 255; i < 512; i++) EXP[i] = EXP[i - 255];
    }

    const gfMul = (a, b) => (a === 0 || b === 0 ? 0 : EXP[LOG[a] + LOG[b]]);

    const rsGenerator = (degree) => {
      let poly = [1];
      for (let i = 0; i < degree; i++) {
        const next = new Array(poly.length + 1).fill(0);
        const factor = EXP[i];
        for (let j = 0; j < poly.length; j++) {
          next[j] ^= poly[j];
          next[j + 1] ^= gfMul(poly[j], factor);
        }
        poly = next;
      }
      return poly;
    };

    const rsRemainder = (data, ecLen) => {
      const gen = rsGenerator(ecLen);
      const res = new Uint8Array(data.length + ecLen);
      res.set(data);
      for (let i = 0; i < data.length; i++) {
        const coef = res[i];
        if (coef !== 0) {
          for (let j = 0; j < gen.length; j++) {
            res[i + j] ^= gfMul(gen[j], coef);
          }
        }
      }
      return res.slice(data.length);
    };

    // [version, ecPerBlock, g1Count, g1Data, g2Count, g2Data, alignCenters]
    const SPECS_M = [
      [1, 10, 1, 16, 0, 0, []],
      [2, 16, 1, 28, 0, 0, [6, 18]],
      [3, 26, 1, 44, 0, 0, [6, 22]],
      [4, 18, 2, 32, 0, 0, [6, 26]],
      [5, 24, 2, 43, 0, 0, [6, 30]],
      [6, 16, 4, 27, 0, 0, [6, 34]],
      [7, 18, 4, 31, 0, 0, [6, 22, 38]],
      [8, 22, 2, 38, 2, 39, [6, 24, 42]],
      [9, 22, 3, 36, 2, 37, [6, 26, 46]],
      [10, 26, 4, 43, 1, 44, [6, 28, 50]],
    ];

    const encodeDataBytes = (text) => {
      const utf8 = new TextEncoder().encode(text);
      let spec = null;
      for (const s of SPECS_M) {
        const totalData = s[2] * s[3] + s[4] * s[5];
        const ccBits = s[0] >= 10 ? 16 : 8;
        const cap = Math.floor((totalData * 8 - 4 - ccBits) / 8);
        if (utf8.length <= cap) {
          spec = s;
          break;
        }
      }
      if (!spec) {
        throw new Error('QR payload too long');
      }

      const [ver, ecLen, g1c, g1d, g2c, g2d] = spec;
      const totalData = g1c * g1d + g2c * g2d;
      const bits = [];
      const pushBits = (val, len) => {
        for (let i = len - 1; i >= 0; i--) bits.push((val >>> i) & 1);
      };

      pushBits(0b0100, 4); // Byte mode
      pushBits(utf8.length, ver >= 10 ? 16 : 8);
      for (const b of utf8) pushBits(b, 8);

      const maxBits = totalData * 8;
      for (let i = 0; i < 4 && bits.length < maxBits; i++) bits.push(0);
      while (bits.length % 8 !== 0) bits.push(0);
      let padByte = 0;
      while (bits.length < maxBits) {
        pushBits(padByte % 2 === 0 ? 0xec : 0x11, 8);
        padByte++;
      }

      const dataBytes = new Uint8Array(totalData);
      for (let i = 0; i < totalData; i++) {
        let v = 0;
        for (let b = 0; b < 8; b++) v = (v << 1) | bits[i * 8 + b];
        dataBytes[i] = v;
      }

      const dataBlocks = [];
      const ecBlocks = [];
      let offset = 0;
      for (let i = 0; i < g1c; i++) {
        const blk = dataBytes.slice(offset, offset + g1d);
        dataBlocks.push(blk);
        ecBlocks.push(rsRemainder(blk, ecLen));
        offset += g1d;
      }
      for (let i = 0; i < g2c; i++) {
        const blk = dataBytes.slice(offset, offset + g2d);
        dataBlocks.push(blk);
        ecBlocks.push(rsRemainder(blk, ecLen));
        offset += g2d;
      }

      const out = [];
      const maxDataLen = Math.max(g1d, g2d);
      for (let i = 0; i < maxDataLen; i++) {
        for (const blk of dataBlocks) {
          if (i < blk.length) out.push(blk[i]);
        }
      }
      for (let i = 0; i < ecLen; i++) {
        for (const blk of ecBlocks) out.push(blk[i]);
      }

      return { spec, codewords: new Uint8Array(out) };
    };

    const buildMatrix = (text) => {
      const { spec, codewords } = encodeDataBytes(text);
      const ver = spec[0];
      const align = spec[6];
      const size = 17 + 4 * ver;
      const modules = Array.from({ length: size }, () => new Int8Array(size));
      const isFunc = Array.from({ length: size }, () => new Uint8Array(size));

      const setFunc = (r, c, dark) => {
        if (r < 0 || c < 0 || r >= size || c >= size) return;
        modules[r][c] = dark ? 1 : 0;
        isFunc[r][c] = 1;
      };

      const drawFinder = (r0, c0) => {
        for (let dr = -1; dr <= 7; dr++) {
          for (let dc = -1; dc <= 7; dc++) {
            const r = r0 + dr;
            const c = c0 + dc;
            if (r < 0 || c < 0 || r >= size || c >= size) continue;
            const inBox = dr >= 0 && dr <= 6 && dc >= 0 && dc <= 6;
            const dark =
              inBox &&
              (dr === 0 || dr === 6 || dc === 0 || dc === 6 || (dr >= 2 && dr <= 4 && dc >= 2 && dc <= 4));
            setFunc(r, c, dark);
          }
        }
      };

      drawFinder(0, 0);
      drawFinder(0, size - 7);
      drawFinder(size - 7, 0);

      // Alignment patterns
      for (const ar of align) {
        for (const ac of align) {
          if (isFunc[ar][ac]) continue;
          for (let dr = -2; dr <= 2; dr++) {
            for (let dc = -2; dc <= 2; dc++) {
              const dark = Math.max(Math.abs(dr), Math.abs(dc)) !== 1;
              setFunc(ar + dr, ac + dc, dark);
            }
          }
        }
      }

      // Timing patterns
      for (let i = 8; i < size - 8; i++) {
        if (!isFunc[6][i]) setFunc(6, i, i % 2 === 0);
        if (!isFunc[i][6]) setFunc(i, 6, i % 2 === 0);
      }

      // Dark module & reserve format info areas
      setFunc(size - 8, 8, true);
      for (let i = 0; i < 9; i++) {
        if (!isFunc[8][i]) setFunc(8, i, false);
        if (!isFunc[i][8]) setFunc(i, 8, false);
      }
      for (let i = 0; i < 8; i++) {
        if (!isFunc[8][size - 1 - i]) setFunc(8, size - 1 - i, false);
        if (!isFunc[size - 1 - i][8]) setFunc(size - 1 - i, 8, false);
      }

      // Version info (v7+)
      if (ver >= 7) {
        let rem = ver;
        for (let i = 0; i < 12; i++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1f25);
        const vbits = (ver << 12) | rem;
        for (let i = 0; i < 18; i++) {
          const bit = ((vbits >>> i) & 1) === 1;
          const a = size - 11 + (i % 3);
          const b = Math.floor(i / 3);
          setFunc(a, b, bit);
          setFunc(b, a, bit);
        }
      }

      // Zig-zag bit placement
      let bitIdx = 0;
      const totalBits = codewords.length * 8;
      let dirUp = true;
      for (let right = size - 1; right >= 1; right -= 2) {
        if (right === 6) right = 5;
        for (let step = 0; step < size; step++) {
          const r = dirUp ? size - 1 - step : step;
          for (let j = 0; j < 2; j++) {
            const c = right - j;
            if (!isFunc[r][c]) {
              let dark = 0;
              if (bitIdx < totalBits) {
                dark = (codewords[bitIdx >>> 3] >>> (7 - (bitIdx & 7))) & 1;
              }
              modules[r][c] = dark;
              bitIdx++;
            }
          }
        }
        dirUp = !dirUp;
      }

      const maskCond = (m, r, c) => {
        switch (m) {
          case 0: return (r + c) % 2 === 0;
          case 1: return r % 2 === 0;
          case 2: return c % 3 === 0;
          case 3: return (r + c) % 3 === 0;
          case 4: return (Math.floor(r / 2) + Math.floor(c / 3)) % 2 === 0;
          case 5: return ((r * c) % 2) + ((r * c) % 3) === 0;
          case 6: return (((r * c) % 2) + ((r * c) % 3)) % 2 === 0;
          case 7: return (((r + c) % 2) + ((r * c) % 3)) % 2 === 0;
          default: return false;
        }
      };

      const applyFormat = (grid, mask) => {
        // EC Level M = 00
        const data = (0b00 << 3) | mask;
        let rem = data;
        for (let i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
        const fbits = ((data << 10) | rem) ^ 0x5412;
        for (let i = 0; i <= 5; i++) grid[8][i] = (fbits >>> i) & 1;
        grid[8][7] = (fbits >>> 6) & 1;
        grid[8][8] = (fbits >>> 7) & 1;
        grid[7][8] = (fbits >>> 8) & 1;
        for (let i = 9; i < 15; i++) grid[14 - i][8] = (fbits >>> i) & 1;
        for (let i = 0; i < 8; i++) grid[8][size - 1 - i] = (fbits >>> i) & 1;
        for (let i = 8; i < 15; i++) grid[size - 15 + i][8] = (fbits >>> i) & 1;
      };

      const penaltyScore = (grid) => {
        let score = 0;
        let darkCount = 0;

        // N1 + N3 horizontal & vertical
        for (let r = 0; r < size; r++) {
          let runH = 1;
          let runV = 1;
          for (let c = 0; c < size; c++) {
            darkCount += grid[r][c];
            if (c > 0) {
              if (grid[r][c] === grid[r][c - 1]) runH++;
              else {
                if (runH >= 5) score += runH - 2;
                runH = 1;
              }
              if (grid[c][r] === grid[c - 1][r]) runV++;
              else {
                if (runV >= 5) score += runV - 2;
                runV = 1;
              }
            }
            // N2 2x2 blocks
            if (r < size - 1 && c < size - 1) {
              const v = grid[r][c];
              if (v === grid[r][c + 1] && v === grid[r + 1][c] && v === grid[r + 1][c + 1]) {
                score += 3;
              }
            }
          }
          if (runH >= 5) score += runH - 2;
          if (runV >= 5) score += runV - 2;
        }

        const pct = (darkCount * 100) / (size * size);
        const k = Math.floor(Math.abs(pct - 50) / 5);
        score += k * 10;
        return score;
      };

      let bestMask = 0;
      let bestScore = Infinity;
      let bestGrid = null;

      for (let m = 0; m < 8; m++) {
        const candidate = modules.map((row, r) => {
          const copy = new Int8Array(row);
          for (let c = 0; c < size; c++) {
            if (!isFunc[r][c] && maskCond(m, r, c)) {
              copy[c] ^= 1;
            }
          }
          return copy;
        });
        applyFormat(candidate, m);
        const sc = penaltyScore(candidate);
        if (sc < bestScore) {
          bestScore = sc;
          bestMask = m;
          bestGrid = candidate;
        }
      }

      return { size, grid: bestGrid, mask: bestMask };
    };

    const drawToCanvas = (canvas, text, pxSize = 176) => {
      if (!canvas) return;
      const { size, grid } = buildMatrix(text);
      const quiet = 2;
      const totalModules = size + quiet * 2;
      const dpr = Math.min(window.devicePixelRatio || 1, 3);
      const scale = Math.max(2, Math.floor((pxSize * dpr) / totalModules));
      const actualPx = totalModules * scale;

      canvas.width = actualPx;
      canvas.height = actualPx;
      canvas.style.width = pxSize + 'px';
      canvas.style.height = pxSize + 'px';

      const ctx = canvas.getContext('2d');
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, actualPx, actualPx);
      ctx.fillStyle = '#111111';
      for (let r = 0; r < size; r++) {
        for (let c = 0; c < size; c++) {
          if (grid[r][c]) {
            ctx.fillRect((c + quiet) * scale, (r + quiet) * scale, scale, scale);
          }
        }
      }
    };

    return { drawToCanvas };
  })();

  // =========================================================================
  // 2. Shared Utilities & Language Switcher (used on both index.php & view.php)
  // =========================================================================
  const tr = (key, vars = {}) => {
    let str = T[key] || key;
    for (const [k, v] of Object.entries(vars)) {
      str = str.replaceAll('{' + k + '}', String(v));
    }
    return str;
  };
  const relaySwitchStatus = () => {
    const language = document.documentElement.lang || 'id';
    const labels = {
      id: 'Mengalihkan ke jalur server...',
      en: 'Switching to server relay...',
      zh: '正在切换到服务器中继...',
    };
    return labels[language] || tr('status_switching_relay');
  };

  const formatBytes = (bytes) => {
    if (!Number.isFinite(bytes) || bytes < 1024) return Math.max(0, bytes || 0) + ' B';
    const units = ['KB', 'MB', 'GB', 'TB'];
    let val = bytes / 1024;
    let i = 0;
    while (val >= 1024 && i < units.length - 1) {
      val /= 1024;
      i++;
    }
    return val.toFixed(val >= 10 ? 1 : 2) + ' ' + units[i];
  };

  const setupLanguageSelect = (id) => {
    const sel = document.getElementById(id);
    if (!sel) return;
    sel.addEventListener('change', () => {
      const url = new URL(window.location.href);
      url.searchParams.set('lang', sel.value);
      window.location.href = url.toString();
    });
  };
  setupLanguageSelect('langSwitcher');
  setupLanguageSelect('langSwitcherView');

  const copyText = async (value) => {
    try {
      await navigator.clipboard.writeText(value);
    } catch {
      const field = document.createElement('textarea');
      field.value = value;
      field.style.position = 'fixed';
      field.style.opacity = '0';
      document.body.appendChild(field);
      field.select();
      const copied = document.execCommand('copy');
      field.remove();
      if (!copied) throw new Error('Clipboard access is unavailable');
    }
  };

  const showToast = (message, type = 'info') => {
    let root = $('#sd-toast-root');
    if (!root) {
      root = document.createElement('div');
      root.id = 'sd-toast-root';
      root.setAttribute('aria-live', 'polite');
      root.setAttribute('aria-atomic', 'true');
      document.body.appendChild(root);
    }

    root.replaceChildren();
    const toast = document.createElement('div');
    toast.className = 'sd-toast sd-toast--' + (type === 'warn' ? 'warning' : type);
    const iconElement = document.createElement('span');
    iconElement.className = 'sd-toast-icon';
    iconElement.setAttribute('aria-hidden', 'true');
    iconElement.innerHTML = icon(type === 'success' ? 'check' : type === 'error' || type === 'warn' ? 'warning' : 'info');
    const text = document.createElement('span');
    text.textContent = String(message || '');
    toast.append(iconElement, text);
    root.appendChild(toast);
    window.clearTimeout(root.dismissTimer);
    root.dismissTimer = window.setTimeout(() => {
      if (toast.isConnected) toast.classList.add('is-leaving');
      window.setTimeout(() => toast.remove(), 220);
    }, 3000);
  };

  document.addEventListener('click', async (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;

    const copyButton = target.closest('.btn-copy, [data-action="copy"]');
    if (copyButton) {
      event.preventDefault();
      const url = copyButton.dataset.url
        || copyButton.closest('[data-share-url]')?.dataset.shareUrl
        || ($('#share-url') && $('#share-url').value)
        || window.location.href;
      const label = $('span', copyButton) || copyButton;
      const initialLabel = copyButton.dataset.copyLabel || label.textContent.trim();
      try {
        await copyText(url);
        setClass(copyButton, 'is-copied', true);
        label.textContent = tr('copied');
        window.setTimeout(() => {
          setClass(copyButton, 'is-copied', false);
          if (label.isConnected) label.textContent = initialLabel;
        }, 2000);
      } catch {
        showToast(tr('toast_copy_failed'), 'error');
      }
      return;
    }

    const openButton = target.closest('.btn-open, [data-action="open"]');
    if (openButton) {
      event.preventDefault();
      const url = openButton.dataset.url || openButton.href;
      if (url && url !== '#') window.open(url, '_blank', 'noopener');
    }
  });

  // If on view.php, handle QR rendering, copy button, and sequential download fallback
  if (IS_VIEW_ONLY) {
    const viewQr = document.getElementById('viewQrCanvas');
    if (viewQr && viewQr.dataset.url) {
      QR.drawToCanvas(viewQr, viewQr.dataset.url, 176);
    }

    const seqBtn = document.getElementById('seqDownloadAllBtn');
    if (seqBtn) {
      seqBtn.addEventListener('click', () => {
        const links = Array.from(document.querySelectorAll('.sd-dl-link'));
        links.forEach((a, idx) => {
          setTimeout(() => {
            const iframe = document.createElement('iframe');
            iframe.style.display = 'none';
            iframe.src = a.href;
            document.body.appendChild(iframe);
            setTimeout(() => iframe.remove(), 60000);
          }, idx * 700);
        });
      });
    }
    return;
  }

  // =========================================================================
  // 3. Device Identity, Icons, Toasts & Wake Lock
  // =========================================================================
  const randomId = (len = 12) => {
    const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    const buf = new Uint8Array(len);
    crypto.getRandomValues(buf);
    let out = '';
    for (let i = 0; i < len; i++) out += chars[buf[i] % chars.length];
    return out;
  };

  const detectDeviceProfile = () => {
    const ua = navigator.userAgent || '';
    const isTouchMac = /Macintosh/i.test(ua) && navigator.maxTouchPoints > 1;
    const isIOS = /iPhone|iPad|iPod/i.test(ua) || isTouchMac;
    if (/iPhone|iPod/i.test(ua)) return { defaultName: 'iPhone', deviceType: 'phone', isMobile: true, isIOS: true };
    if (/iPad/i.test(ua) || isTouchMac) return { defaultName: 'iPad', deviceType: 'tablet', isMobile: true, isIOS: true };
    if (/Android/i.test(ua)) {
      const isTab = !/Mobile/i.test(ua);
      return {
        defaultName: isTab ? 'Android Tablet' : 'Android Phone',
        deviceType: isTab ? 'tablet' : 'phone',
        isMobile: true,
        isIOS: false,
      };
    }
    if (/Mac OS X/i.test(ua)) return { defaultName: 'Mac', deviceType: 'laptop', isMobile: false, isIOS };
    if (/Windows/i.test(ua)) return { defaultName: 'Windows PC', deviceType: 'desktop', isMobile: false, isIOS: false };
    if (/Linux/i.test(ua)) return { defaultName: 'Linux PC', deviceType: 'desktop', isMobile: false, isIOS: false };
    return { defaultName: 'Browser', deviceType: 'desktop', isMobile: false, isIOS: false };
  };

  const DEVICE_ICON_SVG = {
    phone: '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="6" y="2" width="12" height="20" rx="3"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>',
    tablet: '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="2" width="16" height="20" rx="2.5"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>',
    laptop: '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="12" rx="2"/><line x1="2" y1="20" x2="22" y2="20"/></svg>',
    desktop: '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>',
  };

  const PIN_PALETTES = [
    ['rgba(0, 113, 227, 0.42)', 'rgba(0, 113, 227, 0.14)'],
    ['rgba(52, 199, 89, 0.42)', 'rgba(52, 199, 89, 0.14)'],
    ['rgba(175, 82, 222, 0.42)', 'rgba(175, 82, 222, 0.14)'],
    ['rgba(255, 149, 0, 0.42)', 'rgba(255, 149, 0, 0.14)'],
    ['rgba(90, 200, 250, 0.45)', 'rgba(90, 200, 250, 0.15)'],
  ];

  const hashString = (str) => {
    let h = 2166136261;
    for (let i = 0; i < str.length; i++) {
      h ^= str.charCodeAt(i);
      h = Math.imul(h, 16777619);
    }
    return h >>> 0;
  };

  const isBlockedFilename = (name) => {
    const lower = String(name || '').toLowerCase();
    const base = lower.split(/[\\/]/).pop() || '';
    if (base === '.htaccess' || base === '.htpasswd') return true;
    const parts = base.replace(/^\.+/, '').split('.');
    if (parts.length < 2) return false;
    const ext = parts[parts.length - 1];
    if ((CFG.blockedExtensions || []).includes(ext)) return true;
    for (let i = 1; i < parts.length; i++) {
      if (['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'cgi', 'pl', 'py', 'sh'].includes(parts[i])) {
        return true;
      }
    }
    return false;
  };

  let wakeLockSentinel = null;
  const acquireWakeLock = async () => {
    if ('wakeLock' in navigator && !wakeLockSentinel) {
      try {
        wakeLockSentinel = await navigator.wakeLock.request('screen');
        wakeLockSentinel.addEventListener('release', () => { wakeLockSentinel = null; });
      } catch {
        // Unsupported or battery saver active — silent fallback
      }
    }
  };
  const releaseWakeLock = async () => {
    if (wakeLockSentinel) {
      try { await wakeLockSentinel.release(); } catch {}
      wakeLockSentinel = null;
    }
  };

  // =========================================================================
  // 4. Application State & DOM References
  // =========================================================================
  const profile = detectDeviceProfile();
  let peerId = sessionStorage.getItem('sharedock_peer_id');
  if (!peerId || !/^[a-zA-Z0-9_-]{8,24}$/.test(peerId)) {
    peerId = randomId(12);
    sessionStorage.setItem('sharedock_peer_id', peerId);
  }

  let deviceName = localStorage.getItem('sharedock_device_name') || profile.defaultName;
  let transportMode = localStorage.getItem('sharedock_transport') || CFG.defaultTransport || 'poll';
  let peersMap = new Map();
  let peersHash = '';
  let selectedPeerId = null;
  let p2pFiles = [];
  let modeBFiles = [];
  let pollAbortCtrl = null;
  let sseSource = null;
  let sseErrorStreak = 0;

  // Active Mode A transfer state (one sender or receiver state machine at a time)
  let activeSend = null;
  let activeRecv = null;

  const dom = {
    onlineCountText: document.getElementById('onlineCountText'),
    headerDeviceName: document.getElementById('headerDeviceName'),
    headerDeviceIcon: document.getElementById('headerDeviceIcon'),
    selfDeviceName: document.getElementById('selfDeviceName'),
    selfAvatar: document.getElementById('selfAvatar'),
    selfNode: document.getElementById('selfNode'),
    renameDeviceBtn: document.getElementById('renameDeviceBtn'),
    headerMenuBtn: document.getElementById('headerMenuBtn'),
    headerDetails: document.getElementById('headerDetails'),
    renameModal: document.getElementById('renameModal'),
    renameForm: document.getElementById('renameForm'),
    renameInput: document.getElementById('renameInput'),
    renameCancelBtn: document.getElementById('renameCancelBtn'),
    transportToggleBtn: document.getElementById('transportToggleBtn'),
    transportLabel: document.getElementById('transportLabel'),
    radarLayout: document.getElementById('radarLayout'),
    radarStage: document.getElementById('radarStage'),
    peersLayer: document.getElementById('peersLayer'),
    beamLayer: document.getElementById('beamLayer'),
    radarEmpty: document.getElementById('radarEmpty'),

    // Send panel
    sharedBackdrop: document.getElementById('sd-backdrop'),
    sendPanel: document.getElementById('sendPanel'),
    sendPeerAvatar: document.getElementById('sendPeerAvatar'),
    sendPanelTitle: document.getElementById('sendPanelTitle'),
    sendPanelSub: document.getElementById('sendPanelSub'),
    closeSendPanelBtn: document.getElementById('closeSendPanelBtn'),
    p2pDropzone: document.getElementById('p2pDropzone'),
    p2pFileInput: document.getElementById('p2pFileInput'),
    p2pFileList: document.getElementById('p2pFileList'),
    p2pSummaryRow: document.getElementById('p2pSummaryRow'),
    p2pSummaryText: document.getElementById('p2pSummaryText'),
    p2pClearBtn: document.getElementById('p2pClearBtn'),
    p2pLargeWarning: document.getElementById('p2pLargeWarning'),
    p2pMobileWarning: document.getElementById('p2pMobileWarning'),
    p2pProgressWrap: document.getElementById('p2pProgressWrap'),
    p2pStatusText: document.getElementById('p2pStatusText'),
    p2pPercentText: document.getElementById('p2pPercentText'),
    p2pProgressFill: document.getElementById('p2pProgressFill'),
    p2pBytesText: document.getElementById('p2pBytesText'),
    p2pChannelTag: document.getElementById('p2pChannelTag'),
    p2pCompleteBurst: document.getElementById('p2pCompleteBurst'),
    p2pCancelBtn: document.getElementById('p2pCancelBtn'),
    p2pSendBtn: document.getElementById('p2pSendBtn'),

    // Incoming modal
    incomingModal: document.getElementById('incomingModal'),
    incomingSenderAvatar: document.getElementById('incomingSenderAvatar'),
    incomingSummary: document.getElementById('incomingSummary'),
    incomingFileList: document.getElementById('incomingFileList'),
    incomingLargeWarning: document.getElementById('incomingLargeWarning'),
    incomingMobileWarning: document.getElementById('incomingMobileWarning'),
    incomingCountdownWrap: document.getElementById('incomingCountdownWrap'),
    incomingCountdown: document.getElementById('incomingCountdown'),
    incomingProgressWrap: document.getElementById('incomingProgressWrap'),
    incomingStatusText: document.getElementById('incomingStatusText'),
    incomingPercentText: document.getElementById('incomingPercentText'),
    incomingProgressFill: document.getElementById('incomingProgressFill'),
    incomingBytesText: document.getElementById('incomingBytesText'),
    incomingChannelTag: document.getElementById('incomingChannelTag'),
    incomingCompleteBurst: document.getElementById('incomingCompleteBurst'),
    incomingActionRow: document.getElementById('incomingActionRow'),
    acceptTransferBtn: document.getElementById('acceptTransferBtn'),
    declineTransferBtn: document.getElementById('declineTransferBtn'),
    incomingCloseBtn: document.getElementById('incomingCloseBtn'),

    // Mode B
    linkQrGrid: document.getElementById('linkQrGrid'),
    modeBDropzone: document.getElementById('dropzone'),
    modeBFileInput: document.getElementById('file-input'),
    modeBFileList: document.getElementById('file-queue'),
    modeBUploadWrap: document.getElementById('modeBUploadWrap'),
    modeBUploadStatus: document.getElementById('modeBUploadStatus'),
    modeBUploadPct: document.getElementById('modeBUploadPct'),
    modeBUploadFill: document.getElementById('modeBUploadFill'),
    modeBUploadBtn: document.getElementById('btn-create-link'),
    uploadForm: document.getElementById('upload-form'),
    modeBResult: document.getElementById('share-result'),
    modeBQrCanvas: document.getElementById('modeBQrCanvas'),
    qrContainer: document.getElementById('qr-container'),
    modeBExpiresText: document.getElementById('modeBExpiresText'),
    modeBShareUrl: document.getElementById('share-url'),
    modeBCopyBtn: document.getElementById('btn-copy'),
    modeBCopyLabel: document.getElementById('modeBCopyLabel'),
    modeBOpenLink: document.getElementById('btn-open'),
    modeBSaveQrBtn: document.getElementById('btn-save-qr'),
    modeBNativeShareBtn: document.getElementById('modeBNativeShareBtn'),
    modeBDeleteBtn: document.getElementById('btn-delete-share'),
    activeSharesList: document.getElementById('active-links-list'),
    activeSharesEmpty: document.getElementById('activeSharesEmpty'),
  };

  const mobileOverlayMedia = window.matchMedia('(max-width: 768px)');
  const overlayElements = Array.from(new Set([
    ...$$('[data-sheet], .modal, .sheet-overlay, .sd-sheet'),
    ...$$('.sd-modal-overlay, .sd-send-panel'),
  ]));
  const sheetElements = overlayElements.filter((el) => el !== dom.sharedBackdrop);
  let lockedScrollY = 0;
  let bodyScrollLocked = false;

  const lockBackgroundScroll = () => {
    if (bodyScrollLocked) return;
    lockedScrollY = window.scrollY;
    document.body.classList.add('sd-no-scroll');
    document.documentElement.classList.add('sd-no-scroll');
    bodyScrollLocked = true;
  };

  const unlockBackgroundScroll = () => {
    if (!bodyScrollLocked) return;
    document.body.classList.remove('sd-no-scroll');
    document.documentElement.classList.remove('sd-no-scroll');
    bodyScrollLocked = false;
    const previousBehavior = document.documentElement.style.scrollBehavior;
    document.documentElement.style.scrollBehavior = 'auto';
    window.scrollTo(0, lockedScrollY);
    document.documentElement.style.scrollBehavior = previousBehavior;
  };

  const syncOverlayEnvironment = () => {
    const hasOpenOverlay = sheetElements.some((el) => el.classList.contains('is-open'));
    if (mobileOverlayMedia.matches && hasOpenOverlay) {
      dom.sharedBackdrop.classList.add('is-open');
      dom.sharedBackdrop.setAttribute('aria-hidden', 'false');
      lockBackgroundScroll();
    } else {
      dom.sharedBackdrop.classList.remove('is-open');
      dom.sharedBackdrop.setAttribute('aria-hidden', 'true');
      unlockBackgroundScroll();
    }
  };

  const openSheet = (sheetId) => {
    const sheet = typeof sheetId === 'string' ? document.getElementById(sheetId) : sheetId;
    if (!sheet || !sheetElements.includes(sheet)) return false;

    overlayElements.forEach((overlay) => {
      if (overlay === sheet) return;
      overlay.classList.remove('is-open', 'open', 'active');
      overlay.setAttribute('aria-hidden', 'true');
    });

    sheet.classList.remove('open', 'active');
    sheet.classList.add('is-open');
    sheet.setAttribute('aria-hidden', 'false');
    syncOverlayEnvironment();
    return true;
  };

  const closeSheet = (sheetId, force = false) => {
    const sheet = typeof sheetId === 'string' ? document.getElementById(sheetId) : sheetId;
    if (!sheet || !sheetElements.includes(sheet)) return false;
    if (sheet === dom.sendPanel && activeSend && !force) return false;
    sheet.classList.remove('is-open', 'open', 'active');
    sheet.setAttribute('aria-hidden', 'true');
    syncOverlayEnvironment();
    return true;
  };

  if (typeof mobileOverlayMedia.addEventListener === 'function') {
    mobileOverlayMedia.addEventListener('change', syncOverlayEnvironment);
  } else if (typeof mobileOverlayMedia.addListener === 'function') {
    mobileOverlayMedia.addListener(syncOverlayEnvironment);
  }

  document.addEventListener('touchmove', (event) => {
    if (!mobileOverlayMedia.matches || !bodyScrollLocked) return;
    const activeSheet = sheetElements.find((el) => el.classList.contains('is-open'));
    if (activeSheet && event.target instanceof Node && activeSheet.contains(event.target)) return;
    event.preventDefault();
  }, { passive: false });

  // Render self identity
  const renderSelfIdentity = () => {
    dom.headerDeviceName.textContent = deviceName;
    dom.selfDeviceName.textContent = deviceName;
    dom.selfAvatar.innerHTML = DEVICE_ICON_SVG[profile.deviceType] || DEVICE_ICON_SVG.desktop;
    dom.headerDeviceIcon.innerHTML = DEVICE_ICON_SVG[profile.deviceType] || DEVICE_ICON_SVG.desktop;
  };
  renderSelfIdentity();

  if (dom.headerMenuBtn && dom.headerDetails) {
    dom.headerMenuBtn.addEventListener('click', () => {
      const expanded = dom.headerMenuBtn.getAttribute('aria-expanded') === 'true';
      dom.headerMenuBtn.setAttribute('aria-expanded', String(!expanded));
      setClass(dom.headerDetails, 'is-expanded', !expanded);
    });
    document.addEventListener('click', (event) => {
      const target = event.target instanceof Node ? event.target : null;
      if (target && !dom.headerMenuBtn.closest('.sd-header-inner').contains(target)) {
        dom.headerMenuBtn.setAttribute('aria-expanded', 'false');
        setClass(dom.headerDetails, 'is-expanded', false);
      }
    });
  }

  // =========================================================================
  // 5. Radar Rendering, Deterministic Pin Positioning & Connection Beam
  // =========================================================================
  const updateConnectionBeam = (targetPeerId) => {
    if (!dom.beamLayer) return;
    if (!targetPeerId) {
      dom.beamLayer.innerHTML = '';
      return;
    }
    const pin = dom.peersLayer.querySelector(`[data-peer-id="${CSS.escape(targetPeerId)}"]`);
    if (!pin) {
      dom.beamLayer.innerHTML = '';
      return;
    }
    const x = pin.style.left;
    const y = pin.style.top;
    dom.beamLayer.innerHTML = `<line class="sd-beam-line" x1="50%" y1="50%" x2="${x}" y2="${y}" />`;
  };

  const getMobilePeerPosition = (peer, pin, width, height, centerX, centerY, layerRect, placedPeers) => {
    const bubble = pin.querySelector('.sd-peer-bubble');
    const label = pin.querySelector('.sd-peer-name');
    const peerWidth = Math.max(pin.offsetWidth, label.offsetWidth);
    const peerHeight = pin.offsetHeight;
    const labelGap = parseFloat(getComputedStyle(label).marginTop) || 0;
    const peerBounds = (x, y) => ({
      left: x - peerWidth / 2,
      right: x + peerWidth / 2,
      top: y - peerHeight / 2,
      bottom: y + peerHeight / 2 + labelGap + label.offsetHeight,
    });
    const localRect = (element) => {
      const rect = element.getBoundingClientRect();
      return {
        left: rect.left - layerRect.left,
        right: rect.right - layerRect.left,
        top: rect.top - layerRect.top,
        bottom: rect.bottom - layerRect.top,
      };
    };
    const overlaps = (a, b, gap) => (
      a.left < b.right + gap
      && a.right + gap > b.left
      && a.top < b.bottom + gap
      && a.bottom + gap > b.top
    );
    const centerBounds = [
      localRect(dom.selfAvatar),
      localRect(dom.selfNode.querySelector('.sd-node-label')),
    ];
    const centerOrbRadius = dom.selfAvatar.offsetWidth / 2;
    const peerOrbRadius = bubble.offsetWidth / 2;
    const minimumRadius = centerOrbRadius + peerOrbRadius + 24;
    const maximumRadius = Math.min(width, height) * 0.42;
    const seedUnit = (salt) => hashString(`${peer.id}:${salt}`) / 0x100000000;
    const initialAngle = seedUnit('mobile-angle') * Math.PI * 2;

    for (let attempt = 0; attempt < 192; attempt++) {
      const angle = attempt === 0
        ? initialAngle
        : seedUnit(`mobile-angle-${attempt}`) * Math.PI * 2;
      const radius = minimumRadius + seedUnit(`mobile-radius-${attempt}`) * (maximumRadius - minimumRadius);
      const x = centerX + Math.cos(angle) * radius;
      const y = centerY + Math.sin(angle) * radius;
      const bounds = peerBounds(x, y);

      if (bounds.left < 0 || bounds.top < 0 || bounds.right > width || bounds.bottom > height) continue;
      if (centerBounds.some((center) => overlaps(bounds, center, 6))) continue;
      if (placedPeers.some((other) => overlaps(bounds, other, 18))) continue;

      return { x, y, bounds };
    }

    return null;
  };

  const positionPeerPins = () => {
    if (!dom.radarStage) return;
    const stageRect = dom.radarStage.getBoundingClientRect();
    const layerRect = dom.peersLayer.getBoundingClientRect();
    const { width, height } = layerRect;
    if (!width || !height) return;

    const mobile = window.matchMedia('(max-width: 768px)').matches;
    const peers = Array.from(peersMap.values());
    const positionOrder = mobile
      ? peers.slice().sort((a, b) => (a.id < b.id ? -1 : a.id > b.id ? 1 : 0))
      : peers;
    const count = peers.length;
    const centerX = stageRect.left + stageRect.width / 2 - layerRect.left;
    const centerY = stageRect.top + stageRect.height / 2 - layerRect.top;

    const placedMobilePeers = [];
    positionOrder.forEach((peer, index) => {
      const pin = dom.peersLayer.querySelector(`[data-peer-id="${CSS.escape(peer.id)}"]`);
      if (!pin) return;

      let x;
      let y;
      if (mobile) {
        pin.classList.add('radar-peer--mobile');
        const position = getMobilePeerPosition(peer, pin, width, height, centerX, centerY, layerRect, placedMobilePeers);
        if (!position) {
          pin.style.visibility = 'hidden';
          return;
        }
        pin.style.visibility = '';
        x = position.x;
        y = position.y;
        placedMobilePeers.push(position.bounds);
      } else {
        pin.classList.remove('radar-peer--mobile');
        pin.style.visibility = '';
        const innerCap = 5;
        const onInner = index < innerCap;
        const ringIdx = onInner ? index : index - innerCap;
        const ringCount = onInner ? Math.min(count, innerCap) : Math.max(1, count - innerCap);
        const radiusPct = onInner ? 30 : 42;
        const baseAngle = onInner ? -Math.PI / 2 : -Math.PI / 2 + Math.PI / ringCount;
        const angle = baseAngle + (2 * Math.PI * ringIdx) / ringCount;
        const leftPct = Math.max(12, Math.min(88, 50 + Math.cos(angle) * radiusPct * 1.08));
        const topPct = Math.max(14, Math.min(86, 50 + Math.sin(angle) * radiusPct * 0.92));
        x = width * leftPct / 100;
        y = height * topPct / 100;
      }

      pin.style.left = (x / width * 100).toFixed(2) + '%';
      pin.style.top = (y / height * 100).toFixed(2) + '%';
    });
  };

  const renderPeers = (peers) => {
    const incomingIds = new Set(peers.map((p) => p.id));

    // Fade-out peers that left
    for (const [id] of peersMap.entries()) {
      if (!incomingIds.has(id)) {
        peersMap.delete(id);
        const existingEl = dom.peersLayer.querySelector(`[data-peer-id="${CSS.escape(id)}"]`);
        if (existingEl && !existingEl.classList.contains('is-leaving')) {
          existingEl.classList.add('is-leaving');
          setTimeout(() => existingEl.remove(), 340);
        }
        if (selectedPeerId === id && !activeSend) {
          closeSendPanel();
        }
      }
    }

    // Update or create pins
    peers.forEach((peer) => {
      peersMap.set(peer.id, peer);
    });

    const sorted = Array.from(peersMap.values());
    const count = sorted.length;
    dom.onlineCountText.textContent = tr('online_count', { n: count + 1 });
    dom.radarEmpty.hidden = count > 0;

    sorted.forEach((peer, index) => {
      let pin = dom.peersLayer.querySelector(`[data-peer-id="${CSS.escape(peer.id)}"]`);
      const isNew = !pin;
      if (isNew) {
        pin = document.createElement('button');
        pin.type = 'button';
        pin.className = 'sd-peer-pin';
        pin.dataset.peerId = peer.id;
        const palette = PIN_PALETTES[hashString(peer.id) % PIN_PALETTES.length];
        pin.style.setProperty('--pin-ring', palette[0]);
        pin.style.setProperty('--pin-glow', palette[1]);
        pin.style.setProperty('--float-delay', ((index % 5) * -0.7) + 's');
        pin.addEventListener('click', () => openSendPanel(peer.id));
        dom.peersLayer.appendChild(pin);
      }

      pin.classList.toggle('is-selected', selectedPeerId === peer.id);
      pin.setAttribute('aria-label', tr('send_to', { name: peer.name }));
      pin.title = peer.name + (peer.sameNetwork ? ' · ' + tr('same_network') : '');

      const iconSvg = DEVICE_ICON_SVG[peer.deviceType] || DEVICE_ICON_SVG.desktop;
      pin.innerHTML = `
        <span class="sd-peer-bubble">
          ${iconSvg}
          <span class="sd-peer-online-dot" aria-hidden="true"></span>
        </span>
        <span class="sd-peer-name">${escapeHtml(peer.name)}</span>
      `;
    });

    positionPeerPins();

    if (activeSend && activeSend.to) {
      updateConnectionBeam(activeSend.to);
    } else if (activeRecv && activeRecv.from) {
      updateConnectionBeam(activeRecv.from);
    }
  };

  let radarPositionFrame = 0;
  const scheduleRadarReposition = () => {
    if (radarPositionFrame) cancelAnimationFrame(radarPositionFrame);
    radarPositionFrame = requestAnimationFrame(() => {
      radarPositionFrame = 0;
      positionPeerPins();
      if (activeSend && activeSend.to) updateConnectionBeam(activeSend.to);
      else if (activeRecv && activeRecv.from) updateConnectionBeam(activeRecv.from);
    });
  };
  window.addEventListener('resize', scheduleRadarReposition);
  window.addEventListener('orientationchange', scheduleRadarReposition);

  const escapeHtml = (str) => {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
  };

  // =========================================================================
  // 6. Presence Registration, Heartbeat, Long-Poll & Optional SSE
  // =========================================================================
  const registerPeer = async () => {
    try {
      const res = await fetch('register.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': CFG.csrfToken,
        },
        body: JSON.stringify({
          peerId,
          name: deviceName,
          deviceType: profile.deviceType,
          action: 'heartbeat',
        }),
      });
      if (!res.ok) return;
      const data = await res.json();
      if (data.ok && Array.isArray(data.peers)) {
        renderPeers(data.peers);
      }
    } catch {
      // Transient network errors handled by poll loop reconnect
    }
  };

  const postSignal = async (to, type, transferId, payload = {}) => {
    const res = await fetch('signal.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': CFG.csrfToken,
      },
      body: JSON.stringify({
        from: peerId,
        to,
        type,
        transferId,
        payload,
      }),
    });
    const data = await res.json().catch(() => ({ ok: false }));
    if (!res.ok || !data.ok) {
      throw new Error(data.error || 'Signaling error');
    }
    return data;
  };

  const handleIncomingEvents = (events) => {
    if (!Array.isArray(events)) return;
    for (const ev of events) {
      switch (ev.type) {
        case 'transfer-request':
          onIncomingTransferRequest(ev);
          break;
        case 'transfer-accept':
          onSenderAccepted(ev);
          break;
        case 'transfer-decline':
          onSenderDeclined(ev);
          break;
        case 'transfer-cancel':
          onTransferCancelledByPeer(ev);
          break;
        case 'transfer-complete':
          onTransferCompletedSignal(ev);
          break;
        case 'webrtc-offer':
          onWebRtcOffer(ev);
          break;
        case 'webrtc-answer':
          onWebRtcAnswer(ev);
          break;
        case 'webrtc-ice':
          onWebRtcIce(ev);
          break;
        case 'relay-ready':
          onRelayReady(ev);
          break;
        default:
          break;
      }
    }
  };

  const stopRealtime = () => {
    if (pollAbortCtrl) {
      pollAbortCtrl.abort();
      pollAbortCtrl = null;
    }
    if (sseSource) {
      sseSource.close();
      sseSource = null;
    }
  };

  const startLongPollLoop = async (isInitial = true) => {
    stopRealtime();
    let first = isInitial;
    let backoff = 800;

    while (transportMode === 'poll') {
      pollAbortCtrl = new AbortController();
      try {
        const qs = new URLSearchParams({
          peerId,
          hash: peersHash,
          init: first ? '1' : '0',
        });
        const res = await fetch('poll.php?' + qs.toString(), {
          signal: pollAbortCtrl.signal,
          cache: 'no-store',
        });
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();
        first = false;
        backoff = 800;

        if (data.ok) {
          if (data.peersHash) peersHash = data.peersHash;
          if (Array.isArray(data.peers)) renderPeers(data.peers);
          if (Array.isArray(data.events) && data.events.length > 0) {
            handleIncomingEvents(data.events);
          }
        }
      } catch (err) {
        if (err && err.name === 'AbortError') return;
        if (backoff === 800) showToast(tr('toast_reconnecting'), 'warn', 2400);
        await new Promise((r) => setTimeout(r, backoff));
        backoff = Math.min(backoff * 1.8, 8000);
      }
    }
  };

  const startSseStream = () => {
    stopRealtime();
    if (typeof EventSource === 'undefined') {
      transportMode = 'poll';
      updateTransportUi();
      startLongPollLoop(true);
      return;
    }

    const qs = new URLSearchParams({ peerId });
    sseSource = new EventSource('sse.php?' + qs.toString());

    sseSource.addEventListener('update', (event) => {
      sseErrorStreak = 0;
      try {
        const data = JSON.parse(event.data);
        if (data.peersHash) peersHash = data.peersHash;
        if (Array.isArray(data.peers)) renderPeers(data.peers);
        if (Array.isArray(data.events) && data.events.length > 0) {
          handleIncomingEvents(data.events);
        }
      } catch {}
    });

    sseSource.addEventListener('reconnect', () => {
      if (transportMode === 'sse') {
        startSseStream();
      }
    });

    sseSource.onerror = () => {
      sseErrorStreak++;
      // Graceful fallback to long-poll if shared host buffers or drops SSE
      if (sseErrorStreak >= 2) {
        transportMode = 'poll';
        localStorage.setItem('sharedock_transport', 'poll');
        updateTransportUi();
        startLongPollLoop(true);
      }
    };
  };

  const updateTransportUi = () => {
    if (dom.transportLabel) {
      dom.transportLabel.textContent = tr('live_label');
      dom.transportToggleBtn.title = tr('transport_hint') + ' · ' + (transportMode === 'sse' ? tr('transport_sse') : tr('transport_poll'));
    }
  };
  updateTransportUi();

  if (dom.transportToggleBtn) {
    dom.transportToggleBtn.addEventListener('click', () => {
      transportMode = transportMode === 'poll' ? 'sse' : 'poll';
      localStorage.setItem('sharedock_transport', transportMode);
      sseErrorStreak = 0;
      updateTransportUi();
      if (transportMode === 'sse') startSseStream();
      else startLongPollLoop(true);
    });
  }

  // Mobile background-tab caveat: iOS Safari / Android Chrome suspend timers and sockets
  // when backgrounded. Immediately re-register and poll when tab returns to foreground.
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
      registerPeer();
      if (transportMode === 'poll') {
        startLongPollLoop(false);
      }
    }
  });

  // Cleanly notify server when closing/navigating away
  const sendLeaveBeacon = () => {
    if (!navigator.sendBeacon) return;
    const fd = new FormData();
    fd.append('csrf_token', CFG.csrfToken);
    fd.append('peerId', peerId);
    fd.append('action', 'leave');
    navigator.sendBeacon('register.php', fd);
  };
  window.addEventListener('pagehide', sendLeaveBeacon);

  // =========================================================================
  // 7. Rename Device Modal
  // =========================================================================
  const closeRenameModal = () => {
    closeSheet(dom.renameModal);
  };

  const openRenameModal = () => {
    if (activeSend || (activeRecv && activeRecv.accepted)) return;
    if (activeRecv) declineIncoming();
    closeSendPanel();
    closeSheet(dom.incomingModal, true);
    dom.renameInput.value = deviceName;
    openSheet('renameModal');
    setTimeout(() => dom.renameInput.focus(), 50);
  };
  dom.renameDeviceBtn.addEventListener('click', openRenameModal);
  dom.selfNode.addEventListener('click', openRenameModal);
  dom.renameCancelBtn.addEventListener('click', closeRenameModal);
  dom.renameModal.addEventListener('click', (e) => {
    if (e.target === dom.renameModal) closeRenameModal();
  });
  dom.renameForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const val = dom.renameInput.value.trim().slice(0, 40);
    if (!val) return;
    const submitButton = $('button[type="submit"]', dom.renameForm);
    if (submitButton) submitButton.disabled = true;
    try {
      const response = await fetch('register.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': CFG.csrfToken,
        },
        body: JSON.stringify({ peerId, name: val, action: 'rename' }),
      });
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error(result.error || tr('err_rename_failed'));
      deviceName = result.name || val;
      localStorage.setItem('sharedock_device_name', deviceName);
      renderSelfIdentity();
      closeRenameModal();
      await registerPeer();
      showToast(tr('toast_name_updated'), 'success');
    } catch (error) {
      showToast(error.message || tr('err_rename_failed'), 'error');
    } finally {
      if (submitButton) submitButton.disabled = false;
    }
  });

  // =========================================================================
  // 8. Mode A Send Panel & File Selection
  // =========================================================================
  const openSendPanel = (targetId) => {
    const peer = peersMap.get(targetId);
    if (!peer) return;
    if (activeRecv) return;
    closeRenameModal();
    selectedPeerId = targetId;
    dom.sendPeerAvatar.innerHTML = DEVICE_ICON_SVG[peer.deviceType] || DEVICE_ICON_SVG.desktop;
    dom.sendPanelTitle.textContent = tr('send_to', { name: peer.name });
    dom.sendPanelSub.textContent = peer.sameNetwork ? tr('same_network') : tr('channel_p2p');
    dom.radarLayout.classList.add('has-panel');
    openSheet('sendPanel');
    dom.p2pMobileWarning.hidden = !profile.isMobile;

    dom.peersLayer.querySelectorAll('.sd-peer-pin').forEach((el) => {
      el.classList.toggle('is-selected', el.dataset.peerId === targetId);
    });
  };

  const closeSendPanel = () => {
    if (activeSend) return;
    selectedPeerId = null;
    dom.radarLayout.classList.remove('has-panel');
    closeSheet(dom.sendPanel);
    dom.peersLayer.querySelectorAll('.sd-peer-pin').forEach((el) => el.classList.remove('is-selected'));
  };

  dom.closeSendPanelBtn.addEventListener('click', closeSendPanel);
  dom.sharedBackdrop.addEventListener('click', () => {
    const activeOverlay = overlayElements.find((el) => el.classList.contains('is-open'));
    if (activeOverlay === dom.sendPanel) {
      closeSendPanel();
    } else if (activeOverlay === dom.renameModal) {
      closeRenameModal();
    } else if (activeOverlay === dom.incomingModal && activeRecv && !activeRecv.accepted) {
      declineIncoming();
    }
  });
  dom.incomingModal.addEventListener('click', (event) => {
    if (event.target === dom.incomingModal && activeRecv && !activeRecv.accepted) declineIncoming();
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    if (dom.renameModal.classList.contains('is-open')) {
      closeRenameModal();
    } else if (activeRecv && !activeRecv.accepted) {
      declineIncoming();
    } else if (!activeRecv) {
      closeSendPanel();
    }
    if (dom.headerMenuBtn && dom.headerDetails) {
      dom.headerMenuBtn.setAttribute('aria-expanded', 'false');
      setClass(dom.headerDetails, 'is-expanded', false);
    }
  });

  const renderP2PFiles = () => {
    if (p2pFiles.length === 0) {
      dom.p2pFileList.hidden = true;
      dom.p2pSummaryRow.hidden = true;
      dom.p2pLargeWarning.hidden = true;
      dom.p2pSendBtn.disabled = true;
      dom.p2pFileList.innerHTML = '';
      return;
    }

    const total = p2pFiles.reduce((acc, f) => acc + f.size, 0);
    dom.p2pFileList.hidden = false;
    dom.p2pSummaryRow.hidden = false;
    dom.p2pLargeWarning.hidden = total <= (CFG.largeFileWarningBytes || 500 * 1024 * 1024);
    dom.p2pSendBtn.disabled = Boolean(activeSend);
    dom.p2pSummaryText.textContent =
      tr('files_count', { n: p2pFiles.length }) + ' · ' + formatBytes(total);

    dom.p2pFileList.innerHTML = '';
    p2pFiles.forEach((file, idx) => {
      const row = document.createElement('div');
      row.className = 'sd-file-row';
      row.innerHTML = `
        <span class="sd-queue-icon" aria-hidden="true">${icon('file')}</span>
        <div class="sd-file-info">
          <div class="sd-file-name">${escapeHtml(file.name)}</div>
          <div class="sd-file-size">${formatBytes(file.size)}</div>
        </div>
        <button type="button" class="sd-file-remove" aria-label="${escapeHtml(tr('remove_file'))}">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      `;
      row.querySelector('.sd-file-remove').addEventListener('click', () => {
        if (activeSend) return;
        p2pFiles.splice(idx, 1);
        renderP2PFiles();
      });
      dom.p2pFileList.appendChild(row);
    });
  };

  const addP2PFiles = (fileList) => {
    const incoming = Array.from(fileList || []);
    for (const f of incoming) {
      if (isBlockedFilename(f.name)) {
        showToast(tr('toast_blocked_file') + ' (' + f.name + ')', 'error');
        continue;
      }
      p2pFiles.push(f);
    }
    renderP2PFiles();
  };

  const wireDropzone = (zone, input, onFiles) => {
    zone.addEventListener('click', () => input.click());
    zone.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        input.click();
      }
    });
    input.addEventListener('change', () => {
      onFiles(input.files);
      input.value = '';
    });
    zone.addEventListener('dragover', (e) => {
      e.preventDefault();
      zone.classList.add('is-dragover');
    });
    zone.addEventListener('dragleave', () => zone.classList.remove('is-dragover'));
    zone.addEventListener('drop', (e) => {
      e.preventDefault();
      zone.classList.remove('is-dragover');
      onFiles(e.dataTransfer.files);
    });
  };

  wireDropzone(dom.p2pDropzone, dom.p2pFileInput, addP2PFiles);
  dom.p2pClearBtn.addEventListener('click', () => {
    if (activeSend) return;
    p2pFiles = [];
    renderP2PFiles();
  });

  // =========================================================================
  // 9. Mode A WebRTC DataChannel (16KB chunks + Backpressure) & Relay Fallback
  // =========================================================================
  const CHUNK_SIZE = 16384; // 16 KB DataChannel chunks (safe across iOS/Android/Desktop)
  const MAX_BUFFERED = 262144; // 256 KB backpressure high-water mark

  const setSendProgress = (pct, bytesSent, totalBytes, statusText, channelLabel) => {
    const clamped = Math.max(0, Math.min(100, Math.round(pct)));
    dom.p2pProgressFill.style.width = clamped + '%';
    dom.p2pPercentText.textContent = clamped + '%';
    dom.p2pBytesText.textContent = formatBytes(bytesSent) + ' / ' + formatBytes(totalBytes);
    if (statusText) dom.p2pStatusText.textContent = statusText;
    if (channelLabel) dom.p2pChannelTag.textContent = channelLabel;
  };

  const startSendStallWatchdog = (s) => {
    clearInterval(s.stallTimer);
    s.lastProgressAt = Date.now();
    const stallLimit = profile.isIOS || s.remoteIsIOS ? 3000 : 4000;
    s.stallTimer = setInterval(() => {
      if (activeSend !== s || s.cancelled || s.mode === 'relay') {
        clearInterval(s.stallTimer);
        return;
      }
      if (Date.now() - s.lastProgressAt >= stallLimit) {
        clearInterval(s.stallTimer);
        startRelayFallbackUpload(s);
      }
    }, 500);
  };

  const cleanupActiveSend = (resetUiDelay = 0) => {
    if (!activeSend) return;
    const s = activeSend;
    clearTimeout(s.acceptTimer);
    clearTimeout(s.iceTimer);
    clearInterval(s.stallTimer);
    try { if (s.dc) s.dc.close(); } catch {}
    try { if (s.pc) s.pc.close(); } catch {}
    activeSend = null;
    updateConnectionBeam(null);
    releaseWakeLock();
    dom.p2pSendBtn.disabled = p2pFiles.length === 0;
    dom.p2pCancelBtn.hidden = false;

    if (resetUiDelay > 0) {
      setTimeout(() => {
        if (!activeSend) {
          dom.p2pProgressWrap.hidden = true;
          dom.p2pCompleteBurst.hidden = true;
        }
      }, resetUiDelay);
    } else {
      dom.p2pProgressWrap.hidden = true;
      dom.p2pCompleteBurst.hidden = true;
    }
  };

  // Start sending files to selected peer
  dom.p2pSendBtn.addEventListener('click', async () => {
    if (!selectedPeerId || p2pFiles.length === 0 || activeSend) return;
    const peer = peersMap.get(selectedPeerId);
    if (!peer) {
      showToast(tr('toast_peer_offline'), 'error');
      return;
    }

    const files = [...p2pFiles];
    const totalBytes = files.reduce((a, f) => a + f.size, 0);
    const transferId = randomId(16);
    const relaySession = randomId(20);

    activeSend = {
      transferId,
      relaySession,
      to: peer.id,
      toName: peer.name,
      remoteIsIOS: false,
      files,
      totalBytes,
      bytesSent: 0,
      cancelled: false,
      mode: 'pending', // 'pending' | 'p2p' | 'relay'
      pc: null,
      dc: null,
      acceptTimer: null,
      iceTimer: null,
      stallTimer: null,
      lastProgressAt: Date.now(),
    };

    dom.p2pSendBtn.disabled = true;
    dom.p2pProgressWrap.hidden = false;
    dom.p2pCompleteBurst.hidden = true;
    dom.p2pCancelBtn.hidden = false;
    setSendProgress(0, 0, totalBytes, tr('status_waiting_accept', { name: peer.name }), tr('channel_p2p'));
    updateConnectionBeam(peer.id);
    acquireWakeLock();

    if (profile.isMobile) {
      showToast(tr('mobile_tab_warning'), 'warn', 4500);
    }

    try {
      await postSignal(peer.id, 'transfer-request', transferId, {
        files: files.map((f) => ({ name: f.name, size: f.size, type: f.type || 'application/octet-stream' })),
        totalBytes,
        senderIsIOS: profile.isIOS,
      });

      // 60-second timeout if receiver never accepts/declines
      activeSend.acceptTimer = setTimeout(() => {
        if (!activeSend || activeSend.transferId !== transferId) return;
        postSignal(peer.id, 'transfer-cancel', transferId, {}).catch(() => {});
        showToast(tr('status_timeout'), 'warn');
        cleanupActiveSend(0);
      }, 60000);
    } catch (err) {
      showToast(tr('status_failed', { reason: err.message }), 'error');
      cleanupActiveSend(0);
    }
  });

  dom.p2pCancelBtn.addEventListener('click', () => {
    if (!activeSend) return;
    const s = activeSend;
    s.cancelled = true;
    postSignal(s.to, 'transfer-cancel', s.transferId, {}).catch(() => {});
    if (s.mode === 'relay') {
      fetch('relay.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CFG.csrfToken },
        body: JSON.stringify({ action: 'cancel', session: s.relaySession }),
      }).catch(() => {});
    }
    showToast(tr('status_cancelled'), 'info');
    cleanupActiveSend(0);
  });

  // Step 2 (Sender): Receiver accepted -> initiate WebRTC Offer & 8s ICE watchdog
  const onSenderAccepted = async (ev) => {
    if (!activeSend || activeSend.transferId !== ev.transferId || activeSend.cancelled) return;
    const s = activeSend;
    const acceptPayload = ev.payload || {};
    s.remoteIsIOS = Boolean(acceptPayload.receiverIsIOS);
    if (s.mode === 'relay') return;
    if (acceptPayload.useRelay || profile.isIOS || s.remoteIsIOS) {
      clearTimeout(s.acceptTimer);
      setSendProgress(0, 0, s.totalBytes, relaySwitchStatus(), tr('channel_relay'));
      await startRelayFallbackUpload(s);
      return;
    }
    if (s.mode !== 'pending') return;
    clearTimeout(s.acceptTimer);

    if (typeof RTCPeerConnection === 'undefined') {
      await startRelayFallbackUpload(s);
      return;
    }

    setSendProgress(0, 0, s.totalBytes, tr('status_connecting_p2p'), tr('channel_p2p'));
    startSendStallWatchdog(s);

    const pc = new RTCPeerConnection({ iceServers: CFG.iceServers || [] });
    s.pc = pc;

    const dc = pc.createDataChannel('sharedock', { ordered: true });
    dc.binaryType = 'arraybuffer';
    dc.bufferedAmountLowThreshold = 65536;
    s.dc = dc;

    // Keep an ICE timeout as a backstop in addition to the byte-progress watchdog.
    s.iceTimer = setTimeout(() => {
      if (activeSend === s && !s.cancelled && s.mode === 'pending') {
        startRelayFallbackUpload(s);
      }
    }, CFG.iceTimeoutMs || 8000);

    pc.onicecandidate = (e) => {
      if (e.candidate && activeSend === s && !s.cancelled && s.mode === 'pending') {
        postSignal(s.to, 'webrtc-ice', s.transferId, { candidate: e.candidate }).catch(() => {});
      }
    };

    pc.oniceconnectionstatechange = () => {
      if (activeSend !== s || s.cancelled) return;
      if (['failed', 'closed'].includes(pc.iceConnectionState) && s.mode !== 'relay') {
        startRelayFallbackUpload(s);
      }
    };

    dc.onopen = () => {
      if (activeSend !== s || s.cancelled || s.mode !== 'pending') return;
      clearTimeout(s.iceTimer);
      s.mode = 'p2p';
      s.lastProgressAt = Date.now();
      sendFilesOverDataChannel(s);
    };

    dc.onerror = () => {
      if (activeSend === s && !s.cancelled && s.mode === 'pending') {
        startRelayFallbackUpload(s);
      }
    };

    try {
      const offer = await pc.createOffer();
      await pc.setLocalDescription(offer);
      await postSignal(s.to, 'webrtc-offer', s.transferId, { sdp: pc.localDescription });
    } catch {
      if (activeSend === s && !s.cancelled && s.mode === 'pending') {
        startRelayFallbackUpload(s);
      }
    }
  };

  const onSenderDeclined = (ev) => {
    if (!activeSend || activeSend.transferId !== ev.transferId) return;
    showToast(tr('status_declined', { name: activeSend.toName }), 'warn');
    cleanupActiveSend(0);
  };

  // Backpressure-aware 16KB DataChannel sender loop
  const waitForBufferDrain = (dc) =>
    new Promise((resolve) => {
      if (dc.bufferedAmount <= MAX_BUFFERED || dc.readyState !== 'open') {
        resolve();
        return;
      }
      const onLow = () => {
        dc.removeEventListener('bufferedamountlow', onLow);
        clearInterval(fallbackPoll);
        resolve();
      };
      dc.addEventListener('bufferedamountlow', onLow);
      // Fallback poll in case browser misses bufferedamountlow edge event
      const fallbackPoll = setInterval(() => {
        if (dc.bufferedAmount <= 65536 || dc.readyState !== 'open') {
          dc.removeEventListener('bufferedamountlow', onLow);
          clearInterval(fallbackPoll);
          resolve();
        }
      }, 40);
    });

  const sendFilesOverDataChannel = async (s) => {
    const dc = s.dc;
    setSendProgress(0, 0, s.totalBytes, tr('status_sending_p2p'), tr('channel_p2p'));

    try {
      for (let i = 0; i < s.files.length; i++) {
        if (s.cancelled || dc.readyState !== 'open') return;
        const file = s.files[i];

        dc.send(JSON.stringify({
          kind: 'file-start',
          index: i,
          name: file.name,
          size: file.size,
          type: file.type || 'application/octet-stream',
        }));

        let offset = 0;
        while (offset < file.size) {
          if (s.cancelled || dc.readyState !== 'open') return;
          if (dc.bufferedAmount > MAX_BUFFERED) {
            await waitForBufferDrain(dc);
          }
          const slice = file.slice(offset, offset + CHUNK_SIZE);
          const buf = await slice.arrayBuffer();
          dc.send(buf);
          offset += buf.byteLength;
          s.bytesSent += buf.byteLength;
          s.lastProgressAt = Date.now();
          const pct = s.totalBytes > 0 ? (s.bytesSent / s.totalBytes) * 100 : 100;
          setSendProgress(pct, s.bytesSent, s.totalBytes, tr('status_sending_p2p'), tr('channel_p2p'));
        }

        dc.send(JSON.stringify({ kind: 'file-end', index: i }));
      }

      dc.send(JSON.stringify({ kind: 'all-done' }));
      setSendProgress(100, s.totalBytes, s.totalBytes, tr('status_complete'), tr('channel_p2p'));
      dom.p2pCancelBtn.hidden = true;
      dom.p2pCompleteBurst.hidden = false;
      postSignal(s.to, 'transfer-complete', s.transferId, {}).catch(() => {});
      cleanupActiveSend(2800);
    } catch (err) {
      if (!s.cancelled && s.mode === 'p2p') {
        showToast(tr('status_failed', { reason: err.message }), 'error');
        cleanupActiveSend(0);
      }
    }
  };

  // Relay Fallback Upload (Sender uploads 1MB chunks to relay.php -> receiver downloads)
  const startRelayFallbackUpload = async (s) => {
    if (s.mode === 'relay' || s.cancelled) return;
    s.mode = 'relay';
    clearTimeout(s.iceTimer);
    clearInterval(s.stallTimer);
    try { if (s.dc) s.dc.close(); } catch {}
    try { if (s.pc) s.pc.close(); } catch {}
    s.dc = null;
    s.pc = null;

    if (s.totalBytes > (CFG.maxRelaySessionSize || 100 * 1024 * 1024)) {
      showToast(tr('relay_too_large'), 'error', 5500);
      postSignal(s.to, 'transfer-cancel', s.transferId, {}).catch(() => {});
      cleanupActiveSend(0);
      return;
    }

    showToast(relaySwitchStatus(), 'info', 3200);
    setSendProgress(0, 0, s.totalBytes, relaySwitchStatus(), tr('channel_relay'));

    const chunkSize = CFG.maxRelayChunkSize || 1024 * 1024;
    const manifest = s.files.map((f) => ({
      name: f.name,
      size: f.size,
      type: f.type || 'application/octet-stream',
      totalChunks: Math.max(1, Math.ceil(f.size / chunkSize)),
    }));

    try {
      const initRes = await fetch('relay.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CFG.csrfToken },
        body: JSON.stringify({
          action: 'init',
          session: s.relaySession,
          transferId: s.transferId,
          from: peerId,
          to: s.to,
          files: manifest,
        }),
      });
      const initData = await initRes.json();
      if (!initRes.ok || !initData.ok) {
        throw new Error(initData.error || 'Relay init failed');
      }

      let uploaded = 0;
      setSendProgress(0, uploaded, s.totalBytes, tr('status_uploading_relay'), tr('channel_relay'));
      for (let fIdx = 0; fIdx < s.files.length; fIdx++) {
        const file = s.files[fIdx];
        const totalChunks = manifest[fIdx].totalChunks;
        for (let cIdx = 0; cIdx < totalChunks; cIdx++) {
          if (s.cancelled) return;
          const start = cIdx * chunkSize;
          const end = Math.min(file.size, start + chunkSize);
          const blob = file.slice(start, end);

          const fd = new FormData();
          fd.append('csrf_token', CFG.csrfToken);
          fd.append('action', 'chunk');
          fd.append('session', s.relaySession);
          fd.append('fileIndex', String(fIdx));
          fd.append('chunkIndex', String(cIdx));
          fd.append('chunk', blob, 'chunk.bin');

          const cRes = await fetch('relay.php', { method: 'POST', body: fd });
          const cData = await cRes.json();
          if (!cRes.ok || !cData.ok) {
            throw new Error(cData.error || 'Relay chunk failed');
          }

          uploaded += end - start;
          const pct = s.totalBytes > 0 ? (uploaded / s.totalBytes) * 100 : 100;
          setSendProgress(pct, uploaded, s.totalBytes, tr('status_uploading_relay'), tr('channel_relay'));
        }
      }

      const finRes = await fetch('relay.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CFG.csrfToken },
        body: JSON.stringify({ action: 'finalize', session: s.relaySession }),
      });
      const finData = await finRes.json();
      if (!finRes.ok || !finData.ok) {
        throw new Error(finData.error || 'Relay finalize failed');
      }

      setSendProgress(100, s.totalBytes, s.totalBytes, tr('status_waiting_relay_dl'), tr('channel_relay'));
    } catch (err) {
      if (!s.cancelled) {
        showToast(tr('status_failed', { reason: err.message }), 'error');
        cleanupActiveSend(0);
      }
    }
  };

  // =========================================================================
  // 10. Receiver Flow (Incoming Modal, Accept/Decline, P2P & Relay Download)
  // =========================================================================
  const setRecvProgress = (pct, bytesRecv, totalBytes, statusText, channelLabel) => {
    const clamped = Math.max(0, Math.min(100, Math.round(pct)));
    dom.incomingProgressFill.style.width = clamped + '%';
    dom.incomingPercentText.textContent = clamped + '%';
    dom.incomingBytesText.textContent = formatBytes(bytesRecv) + ' / ' + formatBytes(totalBytes);
    if (statusText) dom.incomingStatusText.textContent = statusText;
    if (channelLabel) dom.incomingChannelTag.textContent = channelLabel;
  };

  const requestRelayFromSender = (r) => {
    if (activeRecv !== r || r.relayRequested) return;
    r.relayRequested = true;
    r.mode = 'relay-pending';
    clearInterval(r.stallTimer);
    setRecvProgress(r.totalBytes > 0 ? (r.receivedBytes / r.totalBytes) * 100 : 0, r.receivedBytes, r.totalBytes, relaySwitchStatus(), tr('channel_relay'));
    try { if (r.dc) r.dc.close(); } catch {}
    try { if (r.pc) r.pc.close(); } catch {}
    r.dc = null;
    r.pc = null;
    postSignal(r.from, 'transfer-accept', r.transferId, {
      useRelay: true,
      receiverIsIOS: profile.isIOS,
    }).catch((error) => {
      if (activeRecv === r) {
        showToast(tr('status_failed', { reason: error.message }), 'error');
        cleanupActiveRecv(0);
      }
    });
  };

  const startRecvStallWatchdog = (r) => {
    clearInterval(r.stallTimer);
    r.lastProgressAt = Date.now();
    const stallLimit = profile.isIOS || r.remoteIsIOS ? 3000 : 4000;
    r.stallTimer = setInterval(() => {
      if (activeRecv !== r || !r.accepted || r.mode === 'relay' || r.mode === 'relay-pending') {
        clearInterval(r.stallTimer);
        return;
      }
      if (Date.now() - r.lastProgressAt >= stallLimit) requestRelayFromSender(r);
    }, 500);
  };

  const saveReceivedBlob = async (blob, filename) => {
    // Use File System Access API when supported, with automatic fallback to <a download>
    if (typeof window.showSaveFilePicker === 'function') {
      try {
        const handle = await window.showSaveFilePicker({ suggestedName: filename });
        const writable = await handle.createWritable();
        await writable.write(blob);
        await writable.close();
        return;
      } catch (err) {
        if (err && err.name === 'AbortError') return;
        // Fall through to <a download> if gesture expired after transfer
      }
    }

    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.style.display = 'none';
    document.body.appendChild(a);
    a.click();
    setTimeout(() => {
      a.remove();
      URL.revokeObjectURL(url);
    }, 10000);
  };

  const cleanupActiveRecv = (closeModalDelay = 0) => {
    if (!activeRecv) return;
    const r = activeRecv;
    clearInterval(r.countdownInterval);
    clearInterval(r.stallTimer);
    try { if (r.dc) r.dc.close(); } catch {}
    try { if (r.pc) r.pc.close(); } catch {}
    activeRecv = null;
    updateConnectionBeam(null);
    releaseWakeLock();

    const hideModal = () => {
      if (!activeRecv) {
        closeSheet(dom.incomingModal, true);
        dom.incomingProgressWrap.hidden = true;
        dom.incomingCompleteBurst.hidden = true;
        dom.incomingCloseBtn.hidden = true;
        dom.incomingActionRow.hidden = false;
        dom.incomingCountdownWrap.hidden = false;
      }
    };

    if (closeModalDelay > 0) {
      setTimeout(hideModal, closeModalDelay);
    } else {
      hideModal();
    }
  };

  const onIncomingTransferRequest = (ev) => {
    if (activeRecv || activeSend) {
      postSignal(ev.from, 'transfer-decline', ev.transferId, {}).catch(() => {});
      return;
    }

    closeRenameModal();
    closeSendPanel();
    const files = Array.isArray(ev.payload?.files) ? ev.payload.files : [];
    const totalBytes = Number(ev.payload?.totalBytes || 0);
    let secondsLeft = 60;

    activeRecv = {
      transferId: ev.transferId,
      from: ev.from,
      fromName: ev.fromName || 'Device',
      fromType: ev.fromType || 'desktop',
      remoteIsIOS: Boolean(ev.payload?.senderIsIOS),
      relayRequested: false,
      mode: 'pending',
      lastProgressAt: Date.now(),
      stallTimer: null,
      files,
      totalBytes,
      receivedBytes: 0,
      accepted: false,
      pc: null,
      dc: null,
      pendingIce: [],
      currentFileMeta: null,
      currentChunks: [],
      countdownInterval: null,
    };

    dom.incomingSenderAvatar.innerHTML = DEVICE_ICON_SVG[activeRecv.fromType] || DEVICE_ICON_SVG.desktop;
    dom.incomingSummary.textContent = tr('incoming_from', {
      name: activeRecv.fromName,
      n: files.length,
      size: formatBytes(totalBytes),
    });

    dom.incomingFileList.innerHTML = '';
    files.forEach((f) => {
      const row = document.createElement('div');
      row.className = 'sd-file-row';
      row.innerHTML = `
        <span class="sd-queue-icon" aria-hidden="true">${icon('file')}</span>
        <div class="sd-file-info">
          <div class="sd-file-name">${escapeHtml(f.name)}</div>
          <div class="sd-file-size">${formatBytes(Number(f.size || 0))}</div>
        </div>
      `;
      dom.incomingFileList.appendChild(row);
    });

    dom.incomingLargeWarning.hidden = totalBytes <= (CFG.largeFileWarningBytes || 500 * 1024 * 1024);
    dom.incomingMobileWarning.hidden = !profile.isMobile;
    dom.incomingProgressWrap.hidden = true;
    dom.incomingCompleteBurst.hidden = true;
    dom.incomingActionRow.hidden = false;
    dom.incomingCloseBtn.hidden = true;
    dom.incomingCountdownWrap.hidden = false;
    dom.incomingCountdown.textContent = tr('auto_decline_in', { s: secondsLeft });
    openSheet('incomingModal');

    activeRecv.countdownInterval = setInterval(() => {
      secondsLeft--;
      if (!activeRecv || activeRecv.accepted) {
        clearInterval(activeRecv?.countdownInterval);
        return;
      }
      dom.incomingCountdown.textContent = tr('auto_decline_in', { s: Math.max(0, secondsLeft) });
      if (secondsLeft <= 0) {
        declineIncoming();
      }
    }, 1000);
  };

  const declineIncoming = () => {
    if (!activeRecv) return;
    const r = activeRecv;
    postSignal(r.from, 'transfer-decline', r.transferId, {}).catch(() => {});
    cleanupActiveRecv(0);
  };

  dom.declineTransferBtn.addEventListener('click', declineIncoming);
  dom.incomingCloseBtn.addEventListener('click', () => cleanupActiveRecv(0));

  dom.acceptTransferBtn.addEventListener('click', async () => {
    if (!activeRecv || activeRecv.accepted) return;
    const r = activeRecv;
    r.accepted = true;
    clearInterval(r.countdownInterval);

    dom.incomingActionRow.hidden = true;
    dom.incomingCountdownWrap.hidden = true;
    dom.incomingProgressWrap.hidden = false;
    dom.incomingCloseBtn.hidden = false;
    const preferRelay = profile.isIOS || r.remoteIsIOS;
    r.relayRequested = preferRelay;
    r.mode = preferRelay ? 'relay-pending' : 'pending';
    setRecvProgress(0, 0, r.totalBytes, preferRelay ? relaySwitchStatus() : tr('status_connecting_p2p'), preferRelay ? tr('channel_relay') : tr('channel_p2p'));
    updateConnectionBeam(r.from);
    acquireWakeLock();
    if (!preferRelay) startRecvStallWatchdog(r);

    if (profile.isMobile) {
      showToast(tr('mobile_tab_warning'), 'warn', 4500);
    }

    try {
      await postSignal(r.from, 'transfer-accept', r.transferId, {
        useRelay: preferRelay,
        receiverIsIOS: profile.isIOS,
      });
    } catch (err) {
      showToast(tr('status_failed', { reason: err.message }), 'error');
      cleanupActiveRecv(0);
    }
  });

  // WebRTC Offer / Answer / ICE handlers
  const onWebRtcOffer = async (ev) => {
    if (!activeRecv || activeRecv.transferId !== ev.transferId || !activeRecv.accepted) return;
    const r = activeRecv;
    if (r.relayRequested || profile.isIOS || r.remoteIsIOS) {
      requestRelayFromSender(r);
      return;
    }
    if (typeof RTCPeerConnection === 'undefined') {
      requestRelayFromSender(r);
      return;
    }

    const pc = new RTCPeerConnection({ iceServers: CFG.iceServers || [] });
    r.pc = pc;

    pc.oniceconnectionstatechange = () => {
      if (activeRecv !== r || r.mode === 'relay' || r.mode === 'relay-pending') return;
      if (['failed', 'closed'].includes(pc.iceConnectionState)) requestRelayFromSender(r);
    };

    pc.onicecandidate = (e) => {
      if (e.candidate && activeRecv === r) {
        postSignal(r.from, 'webrtc-ice', r.transferId, { candidate: e.candidate }).catch(() => {});
      }
    };

    pc.ondatachannel = (event) => {
      const dc = event.channel;
      dc.binaryType = 'arraybuffer';
      r.dc = dc;
      setRecvProgress(0, 0, r.totalBytes, tr('status_receiving_p2p'), tr('channel_p2p'));

      dc.onmessage = async (msg) => {
        if (activeRecv !== r) return;
        if (typeof msg.data === 'string') {
          const ctrl = JSON.parse(msg.data);
          if (ctrl.kind === 'file-start') {
            r.currentFileMeta = ctrl;
            r.currentChunks = [];
          } else if (ctrl.kind === 'file-end' && r.currentFileMeta) {
            const blob = new Blob(r.currentChunks, { type: r.currentFileMeta.type || 'application/octet-stream' });
            const fname = r.currentFileMeta.name || 'download';
            r.currentChunks = [];
            r.currentFileMeta = null;
            await saveReceivedBlob(blob, fname);
          } else if (ctrl.kind === 'all-done') {
            setRecvProgress(100, r.totalBytes, r.totalBytes, tr('status_complete'), tr('channel_p2p'));
            dom.incomingCompleteBurst.hidden = false;
            postSignal(r.from, 'transfer-complete', r.transferId, {}).catch(() => {});
            cleanupActiveRecv(2800);
          }
          return;
        }

        const chunkBuf = msg.data instanceof Blob ? await msg.data.arrayBuffer() : msg.data;
        r.currentChunks.push(chunkBuf);
        r.receivedBytes += chunkBuf.byteLength;
        r.lastProgressAt = Date.now();
        const pct = r.totalBytes > 0 ? (r.receivedBytes / r.totalBytes) * 100 : 100;
        setRecvProgress(pct, r.receivedBytes, r.totalBytes, tr('status_receiving_p2p'), tr('channel_p2p'));
      };
    };

    try {
      await pc.setRemoteDescription(new RTCSessionDescription(ev.payload.sdp));
      for (const c of r.pendingIce) {
        await pc.addIceCandidate(new RTCIceCandidate(c)).catch(() => {});
      }
      r.pendingIce = [];

      const answer = await pc.createAnswer();
      await pc.setLocalDescription(answer);
      await postSignal(r.from, 'webrtc-answer', r.transferId, { sdp: pc.localDescription });
    } catch {
      requestRelayFromSender(r);
    }
  };

  const onWebRtcAnswer = async (ev) => {
    if (!activeSend || activeSend.transferId !== ev.transferId || !activeSend.pc || activeSend.mode !== 'pending') {
      return;
    }
    try {
      await activeSend.pc.setRemoteDescription(new RTCSessionDescription(ev.payload.sdp));
    } catch {}
  };

  const onWebRtcIce = async (ev) => {
    const candidate = ev.payload?.candidate;
    if (!candidate) return;

    if (activeSend && activeSend.transferId === ev.transferId && activeSend.pc && activeSend.mode === 'pending') {
      await activeSend.pc.addIceCandidate(new RTCIceCandidate(candidate)).catch(() => {});
    } else if (activeRecv && activeRecv.transferId === ev.transferId) {
      if (activeRecv.pc && activeRecv.pc.remoteDescription) {
        await activeRecv.pc.addIceCandidate(new RTCIceCandidate(candidate)).catch(() => {});
      } else {
        activeRecv.pendingIce.push(candidate);
      }
    }
  };

  // Relay Fallback Download (Receiver)
  const onRelayReady = async (ev) => {
    if (!activeRecv || activeRecv.transferId !== ev.transferId || !activeRecv.accepted) return;
    const r = activeRecv;
    clearInterval(r.stallTimer);
    r.mode = 'relay';
    try { if (r.dc) r.dc.close(); } catch {}
    try { if (r.pc) r.pc.close(); } catch {}
    r.dc = null;
    r.pc = null;

    const session = ev.payload?.session;
    const files = Array.isArray(ev.payload?.files) ? ev.payload.files : [];
    if (!session || files.length === 0) {
      showToast(tr('err_upload_failed'), 'error');
      cleanupActiveRecv(0);
      return;
    }

    setRecvProgress(0, 0, r.totalBytes, tr('status_downloading_relay'), tr('channel_relay'));

    try {
      let downloaded = 0;
      for (const fileMeta of files) {
        if (activeRecv !== r) return;
        const url = `relay.php?session=${encodeURIComponent(session)}&file=${encodeURIComponent(fileMeta.index)}`;
        const res = await fetch(url, { cache: 'no-store' });
        if (!res.ok) throw new Error('Relay download HTTP ' + res.status);

        const chunks = [];
        if (res.body && res.body.getReader) {
          const reader = res.body.getReader();
          while (true) {
            const { done, value } = await reader.read();
            if (done) break;
            chunks.push(value);
            downloaded += value.byteLength;
            const pct = r.totalBytes > 0 ? (downloaded / r.totalBytes) * 100 : 100;
            setRecvProgress(pct, downloaded, r.totalBytes, tr('status_downloading_relay'), tr('channel_relay'));
          }
        } else {
          const buf = await res.arrayBuffer();
          chunks.push(buf);
          downloaded += buf.byteLength;
          const pct = r.totalBytes > 0 ? (downloaded / r.totalBytes) * 100 : 100;
          setRecvProgress(pct, downloaded, r.totalBytes, tr('status_downloading_relay'), tr('channel_relay'));
        }

        const blob = new Blob(chunks, { type: fileMeta.type || 'application/octet-stream' });
        await saveReceivedBlob(blob, fileMeta.name || 'download');
      }

      // Acknowledge so server deletes relay files immediately
      await fetch('relay.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CFG.csrfToken },
        body: JSON.stringify({ action: 'ack', session }),
      }).catch(() => {});

      await postSignal(r.from, 'transfer-complete', r.transferId, {}).catch(() => {});
      setRecvProgress(100, r.totalBytes, r.totalBytes, tr('status_complete'), tr('channel_relay'));
      dom.incomingCompleteBurst.hidden = false;
      cleanupActiveRecv(2800);
    } catch (err) {
      showToast(tr('status_failed', { reason: err.message }), 'error');
      cleanupActiveRecv(0);
    }
  };

  const onTransferCancelledByPeer = (ev) => {
    if (activeSend && activeSend.transferId === ev.transferId) {
      showToast(tr('status_cancelled'), 'warn');
      cleanupActiveSend(0);
    }
    if (activeRecv && activeRecv.transferId === ev.transferId) {
      showToast(tr('status_cancelled'), 'warn');
      cleanupActiveRecv(0);
    }
  };

  const onTransferCompletedSignal = (ev) => {
    if (activeSend && activeSend.transferId === ev.transferId && activeSend.mode === 'relay') {
      setSendProgress(100, activeSend.totalBytes, activeSend.totalBytes, tr('status_complete'), tr('channel_relay'));
      dom.p2pCancelBtn.hidden = true;
      dom.p2pCompleteBurst.hidden = false;
      cleanupActiveSend(2800);
    }
  };

  // =========================================================================
  // 11. Mode B: Link & QR Upload, Copy, Native Share, Persistence
  // =========================================================================
  let currentShareMeta = null;
  const ACTIVE_SHARES_KEY = 'sharedock_active_shares';

  const readActiveShares = () => {
    try {
      const saved = JSON.parse(localStorage.getItem(ACTIVE_SHARES_KEY) || '[]');
      if (!Array.isArray(saved)) return [];
      return saved.filter((share) => {
        if (!share || !share.code || !share.shareUrl || Number(share.expiresAt) * 1000 <= Date.now()) return false;
        try {
          const url = new URL(share.shareUrl, window.location.href);
          return ['http:', 'https:'].includes(url.protocol) && url.origin === window.location.origin;
        } catch {
          return false;
        }
      });
    } catch {
      return [];
    }
  };

  const saveActiveShares = (shares) => {
    localStorage.setItem(ACTIVE_SHARES_KEY, JSON.stringify(shares));
  };

  const renderActiveShares = () => {
    if (!dom.activeSharesList) return;
    const shares = readActiveShares();
    saveActiveShares(shares);
    dom.activeSharesEmpty.hidden = shares.length > 0;
    dom.activeSharesList.querySelectorAll('.sd-active-share-row').forEach((row) => row.remove());

    shares.forEach((share) => {
      const row = document.createElement('article');
      row.className = 'sd-active-share-row';
      row.dataset.shareCode = share.code;
      row.dataset.shareUrl = share.shareUrl;
      const expiry = new Date(Number(share.expiresAt) * 1000);
      const fileCount = Array.isArray(share.files) ? share.files.length : 0;
      row.innerHTML = `
        <div class="sd-active-share-info">
          <div class="sd-active-share-title">${escapeHtml((share.files || []).map((file) => file.name).join(', ') || share.code)}</div>
          <div class="sd-active-share-meta">${escapeHtml(tr('share_file_count', { n: fileCount }))} · ${escapeHtml(tr('expires_in', {
            time: expiry.toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }),
          }))}</div>
        </div>
        <div class="sd-active-share-actions">
          <button type="button" class="sd-btn sd-btn-secondary btn-copy" data-action="copy" data-copy-label="${escapeHtml(tr('share_copy'))}">${escapeHtml(tr('share_copy'))}</button>
          <a class="sd-btn sd-btn-secondary btn-open" data-action="open" data-url="${escapeHtml(share.shareUrl)}" href="${escapeHtml(share.shareUrl)}" target="_blank" rel="noopener">${escapeHtml(tr('share_open'))}</a>
          <button type="button" class="sd-btn sd-btn-danger btn-delete" data-action="delete" data-share-code="${escapeHtml(share.code)}">${escapeHtml(tr('delete_share'))}</button>
        </div>
      `;
      dom.activeSharesList.appendChild(row);
    });
  };

  const deleteShare = async (meta, row = null, button = null) => {
    try {
      const res = await fetch('delete.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CFG.csrfToken },
        body: JSON.stringify({
          code: meta.code,
          deleteToken: meta.deleteToken,
          csrf_token: CFG.csrfToken,
        }),
      });
      const responseText = await res.text();
      let data = {};
      try {
        data = JSON.parse(responseText);
      } catch {
        data = { ok: false, error: tr('err_delete_failed') };
      }
      if (!res.ok || !data.ok) throw new Error(data.error || tr('err_upload_failed'));
      saveActiveShares(readActiveShares().filter((share) => share.code !== meta.code));
      if (localStorage.getItem('sharedock_last_share')) {
        try {
          const lastShare = JSON.parse(localStorage.getItem('sharedock_last_share'));
          if (lastShare && lastShare.code === meta.code) localStorage.removeItem('sharedock_last_share');
        } catch {
          localStorage.removeItem('sharedock_last_share');
        }
      }
      if (row) {
        row.classList.add('is-removing');
        setTimeout(renderActiveShares, 260);
      } else {
        renderActiveShares();
      }
      if (currentShareMeta && currentShareMeta.code === meta.code) {
        currentShareMeta = null;
        dom.modeBResult.hidden = true;
        dom.linkQrGrid.classList.remove('sd-linkqr-grid--split');
      }
      showToast(tr('toast_share_deleted'), 'success');
    } catch (error) {
      if (button) button.disabled = false;
      showToast(error.message || tr('err_upload_failed'), 'error');
    }
  };

  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const button = target && target.closest('.btn-delete, [data-action="delete"]');
    if (!button) return;
    event.preventDefault();
    const code = button.dataset.shareCode || (dom.modeBResult && dom.modeBResult.dataset.shareCode);
    const row = button.closest('.sd-active-share-row');
    const meta = currentShareMeta && currentShareMeta.code === code
      ? currentShareMeta
      : readActiveShares().find((share) => share.code === code);
    if (!meta) {
      showToast(tr('err_delete_failed'), 'error');
      return;
    }
    button.disabled = true;
    deleteShare(meta, row, button);
  });

  const renderModeBFiles = () => {
    if (modeBFiles.length === 0) {
      dom.modeBFileList.hidden = true;
      dom.modeBFileList.innerHTML = '';
      dom.modeBUploadBtn.disabled = true;
      return;
    }

    dom.modeBFileList.hidden = false;
    dom.modeBUploadBtn.disabled = false;
    dom.modeBFileList.innerHTML = '';

    modeBFiles.forEach((f, idx) => {
      const row = document.createElement('div');
      row.className = 'sd-file-row';
      row.innerHTML = `
        <span class="sd-queue-icon" aria-hidden="true">${icon('file')}</span>
        <div class="sd-file-info">
          <div class="sd-file-name">${escapeHtml(f.name)}</div>
          <div class="sd-file-size">${formatBytes(f.size)}</div>
        </div>
        <button type="button" class="sd-file-remove" aria-label="${escapeHtml(tr('remove_file'))}">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      `;
      row.querySelector('.sd-file-remove').addEventListener('click', () => {
        modeBFiles.splice(idx, 1);
        renderModeBFiles();
      });
      dom.modeBFileList.appendChild(row);
    });
  };

  const addModeBFiles = (fileList) => {
    const incoming = Array.from(fileList || []);
    const maxFileSize = Number(CFG.maxFileSize) || 200 * 1024 * 1024;
    for (const f of incoming) {
      if (isBlockedFilename(f.name)) {
        showToast(tr('err_blocked_extension', { file: f.name }), 'error');
        continue;
      }
      if (f.size > maxFileSize) {
        showToast(tr('toast_file_too_large', { max: formatBytes(maxFileSize) }), 'error');
        continue;
      }
      modeBFiles.push(f);
    }
    renderModeBFiles();
  };

  wireDropzone(dom.modeBDropzone, dom.modeBFileInput, addModeBFiles);

  const showShareResult = (meta) => {
    let shareUrl;
    try {
      if (!meta || !meta.code) throw new Error('Missing share code');
      const base = CFG.baseUrl
        ? CFG.baseUrl.replace(/\/?$/, '/')
        : new URL('.', window.location.href).toString();
      let parsedUrl = new URL(meta.url || meta.shareUrl || '', base);
      if (parsedUrl.searchParams.get('c') !== String(meta.code) || !parsedUrl.pathname.endsWith('/view.php')) {
        parsedUrl = new URL('view.php', base);
        parsedUrl.searchParams.set('c', String(meta.code));
      }
      if (!['http:', 'https:'].includes(parsedUrl.protocol)) throw new Error('Invalid URL');
      shareUrl = parsedUrl.toString();
    } catch {
      showToast(tr('err_upload_failed'), 'error');
      return;
    }
    meta.url = shareUrl;
    meta.shareUrl = shareUrl;
    currentShareMeta = meta;
    localStorage.setItem('sharedock_last_share', JSON.stringify(meta));
    const savedShares = readActiveShares().filter((share) => share.code !== meta.code);
    savedShares.unshift(meta);
    saveActiveShares(savedShares.slice(0, 20));
    renderActiveShares();
    dom.modeBResult.hidden = false;
    dom.modeBResult.dataset.shareCode = meta.code || '';
    dom.linkQrGrid.classList.add('sd-linkqr-grid--split');
    dom.modeBShareUrl.value = meta.shareUrl;
    dom.modeBOpenLink.href = meta.shareUrl;
    dom.modeBOpenLink.dataset.url = meta.shareUrl;
    dom.modeBCopyBtn.dataset.url = meta.shareUrl;
    const expDate = new Date((meta.expiresAt || 0) * 1000);
    dom.modeBExpiresText.textContent = tr('expires_in', {
      time: expDate.toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }),
    });
    QR.drawToCanvas(dom.modeBQrCanvas, meta.shareUrl, 176);

    if (typeof navigator.share === 'function') {
      dom.modeBNativeShareBtn.hidden = false;
    }
  };

  // Restore last active share from localStorage if unexpired
  try {
    const saved = JSON.parse(localStorage.getItem('sharedock_last_share') || 'null');
    if (saved && saved.shareUrl && saved.expiresAt * 1000 > Date.now()) {
      showShareResult(saved);
    }
  } catch {}
  renderActiveShares();

  dom.uploadForm.addEventListener('submit', (event) => {
    event.preventDefault();
    if (modeBFiles.length === 0) return;

    const maxFileSize = Number(CFG.maxFileSize) || 200 * 1024 * 1024;
    const oversizedFile = modeBFiles.find((file) => file.size > maxFileSize);
    if (oversizedFile) {
      showToast(tr('toast_file_too_large', { max: formatBytes(maxFileSize) }), 'error');
      return;
    }
    const totalBytes = modeBFiles.reduce((sum, file) => sum + file.size, 0);
    const postLimit = Number(CFG.postMaxBytes) || 0;
    if (postLimit > 0 && totalBytes + 256 * 1024 > postLimit) {
      showToast(tr('toast_post_too_large', { max: formatBytes(postLimit) }), 'error');
      return;
    }

    const fd = new FormData();
    fd.append('csrf_token', CFG.csrfToken);
    for (const f of modeBFiles) {
      fd.append('files[]', f, f.name);
    }

    dom.modeBUploadBtn.disabled = true;
    dom.modeBUploadWrap.hidden = false;
    dom.modeBUploadFill.style.width = '0%';
    dom.modeBUploadPct.textContent = '0%';
    dom.modeBUploadStatus.textContent = tr('uploading_pct', { pct: 0 });

    const xhr = new XMLHttpRequest();
    xhr.open('POST', 'upload.php');

    xhr.upload.onprogress = (e) => {
      if (!e.lengthComputable) return;
      const pct = Math.min(100, Math.round((e.loaded / e.total) * 100));
      dom.modeBUploadFill.style.width = pct + '%';
      dom.modeBUploadPct.textContent = pct + '%';
      dom.modeBUploadStatus.textContent = tr('uploading_pct', { pct });
    };

    xhr.onload = () => {
      dom.modeBUploadWrap.hidden = true;
      let data = null;
      try { data = JSON.parse(xhr.responseText); } catch {}
      if (xhr.status >= 200 && xhr.status < 300 && data && data.ok) {
        modeBFiles = [];
        renderModeBFiles();
        showShareResult(data);
      } else {
        dom.modeBUploadBtn.disabled = false;
        const message = data && typeof data.error === 'string' && !data.error.trim().startsWith('<')
          ? data.error
          : tr('err_upload_failed');
        showToast(message, 'error');
      }
    };

    xhr.onerror = () => {
      dom.modeBUploadWrap.hidden = true;
      dom.modeBUploadBtn.disabled = false;
      showToast(tr('err_upload_failed'), 'error');
    };

    xhr.send(fd);
  });

  dom.modeBSaveQrBtn.addEventListener('click', () => {
    if (!dom.modeBQrCanvas) return;
    const a = document.createElement('a');
    a.href = dom.modeBQrCanvas.toDataURL('image/png');
    a.download = 'ShareDock-QR-' + (currentShareMeta?.code || 'share') + '.png';
    a.click();
  });

  dom.modeBNativeShareBtn.addEventListener('click', async () => {
    if (!currentShareMeta || !navigator.share) return;
    try {
      await navigator.share({
        title: 'ShareDock',
        url: currentShareMeta.shareUrl,
      });
    } catch {}
  });

  // =========================================================================
  // 12. Boot Sequence
  // =========================================================================
  (async () => {
    await registerPeer();
    setInterval(registerPeer, 10000);
    if (transportMode === 'sse') {
      startSseStream();
    } else {
      startLongPollLoop(true);
    }
  })();
})();
