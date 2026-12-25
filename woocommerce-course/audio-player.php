<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Standalone "beautiful" audio player (پلیر صوتی).
 *
 * A self-contained waveform audio player — the same look as the modern course
 * view's audio lesson — that works in the legacy contexts (the Elementor course
 * widgets and the "دوره های من" account accordion) where there is no JS
 * controller to hook into. Each player is just a placeholder div carrying the
 * audio URL; a tiny shared script upgrades it on the client (play/pause,
 * clickable waveform, current/total time in Persian digits).
 *
 * Public API:
 *   nias_audio_player_html($src, $title = '')  → placeholder markup for one file
 *   nias_audio_upgrade_html($html)             → convert <audio>/[audio]/bare
 *                                                audio URLs inside free HTML
 *
 * @package nias-course-widget
 */

/**
 * Print the shared player assets (CSS + JS) once per request.
 */
function nias_audio_player_assets()
{
    static $printed = false;
    if ($printed) {
        return;
    }
    $printed = true;
    if (function_exists('nias_player_print_config')) {
        nias_player_print_config();
    }
    ?>
    <style>
    .nias-ap{--nias-ap-accent:#1e83f0;box-sizing:border-box;display:flex;align-items:center;gap:12px;width:100%;max-width:none;margin:10px 0;padding:12px 16px;border-radius:16px;background:linear-gradient(135deg,#f3f7fb,#e9eef5);border:1px solid #e2e8f0;direction:ltr}
    .nias-ap *{box-sizing:border-box}
    .nias-ap-btn{width:46px;height:46px;flex:none;border:0;border-radius:50%;cursor:pointer;display:flex;align-items:center;justify-content:center;color:#fff;background:var(--nias-ap-accent);box-shadow:0 8px 18px -6px rgba(30,131,240,.55);transition:transform .15s}
    .nias-ap-btn:hover{transform:scale(1.07)}
    .nias-ap-btn svg{width:20px;height:20px;fill:currentColor}
    .nias-ap-ctrl{display:flex;align-items:center;gap:6px;flex:none}
    .nias-ap-skip,.nias-ap-rate{height:32px;min-width:34px;padding:0 8px;border:1px solid #dbe3ef;border-radius:9px;background:#fff;color:#334155;font-size:11.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;transition:background .15s,color .15s,border-color .15s}
    .nias-ap-skip:hover,.nias-ap-rate:hover,.nias-ap-rate.on{border-color:var(--nias-ap-accent);color:var(--nias-ap-accent)}
    .nias-ap-main{flex:1;min-width:0;display:flex;flex-direction:column;gap:6px}
    .nias-ap-wave{display:flex;align-items:center;justify-content:space-between;gap:2px;height:30px;cursor:pointer;direction:ltr;overflow:hidden}
    .nias-ap-bar{flex:0 0 3px;width:3px;min-height:4px;border-radius:99px;background:rgba(30,60,90,.18);transition:background .15s,transform .15s}
    .nias-ap-bar.on{background:var(--nias-ap-accent)}
    .nias-ap-wave:hover .nias-ap-bar{transform:scaleY(1.08)}
    .nias-ap-time{font-size:12.5px;font-weight:600;color:#5b666c;font-variant-numeric:tabular-nums;direction:ltr;display:flex;justify-content:space-between}
    .nias-ap-time .sep{display:none}
    .nias-ap audio{display:none}
    </style>
    <script>
    (function () {
        if (window.NiasAudio) { return; }

        function fa(n) { return String(n).replace(/[0-9]/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); }
        function fmt(t) {
            t = Math.max(0, Math.floor(t || 0));
            var m = Math.floor(t / 60), s = t % 60;
            return fa(m) + ':' + fa(s < 10 ? '0' + s : s);
        }
        var PLAY = '<svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>';
        var PAUSE = '<svg viewBox="0 0 24 24"><path d="M7 5h4v14H7zM13 5h4v14h-4z"/></svg>';
        var PREFS_KEY = 'nias_player_prefs_v1';
        function readPrefs() { try { return JSON.parse(localStorage.getItem(PREFS_KEY)) || {}; } catch (e) { return {}; } }
        function writePrefs(p) { try { localStorage.setItem(PREFS_KEY, JSON.stringify(p)); } catch (e) {} }

        function getCfg() {
            var c = window.NIAS_PLAYER_CONFIG || {};
            var ctrl = c.controls || {};
            var maxSpd = Math.max(1, Math.min(2, Number(c.maxSpeed) || 2));
            var rawSpeeds = Array.isArray(c.speeds) && c.speeds.length ? c.speeds : [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2];
            var speeds = rawSpeeds.map(Number).filter(function (s) { return s > 0 && s <= maxSpd; });
            if (!speeds.length) { speeds = [1]; }
            var defSpd = Math.max(0.5, Math.min(maxSpd, Number(c.defaultSpeed) || 1));
            return {
                accent: c.accent || '#1e83f0',
                showSkip: ctrl.skip !== false,
                showTime: ctrl.time !== false,
                showSpeed: ctrl.speed !== false,
                skipSeconds: Math.max(3, Math.min(60, Number(c.skipSeconds) || 10)),
                speeds: speeds,
                defaultSpeed: defSpd,
                maxSpeed: maxSpd,
                preload: c.preload || 'metadata',
                remember: c.remember !== false,
                seekLock: c.seekLock || 'off',
                pauseHidden: !!c.pauseHidden,
                blockContext: !!(c.blockContext || c.noDownload),
                noDownload: !!c.noDownload
            };
        }

        function build(box) {
            if (!box || box.closest('.nselementory-section .nspanel-content:not(.active)') || box.getAttribute('data-nias-ap-ready') === '1') { return; }
            var src = box.getAttribute('data-src');
            if (!src) { return; }
            box.setAttribute('data-nias-ap-ready', '1');

            var cfg = getCfg();
            if (cfg.accent) { box.style.setProperty('--nias-ap-accent', cfg.accent); }
            if (cfg.blockContext) {
                box.addEventListener('contextmenu', function (ev) { ev.preventDefault(); });
            }

            var NB = Math.max(24, Math.min(160, Math.floor(((box.clientWidth || 600) - 180) / 6))), bars = '';
            for (var i = 0; i < NB; i++) {
                var r = Math.abs(Math.sin((i + 1) * 12.9898) * 43758.5453);
                r = r - Math.floor(r);
                bars += '<span class="nias-ap-bar" data-i="' + i + '" style="height:' + Math.round(24 + r * 76) + '%"></span>';
            }

            var initSpeed = cfg.defaultSpeed;
            if (cfg.remember) {
                var saved = Number(readPrefs().speed);
                if (saved > 0 && saved <= cfg.maxSpeed) { initSpeed = saved; }
            }

            var ctrlHtml = '<div class="nias-ap-ctrl">';
            if (cfg.showSkip) {
                ctrlHtml += '<button type="button" class="nias-ap-skip" data-act="back" aria-label="' + fa(cfg.skipSeconds) + ' ثانیه عقب">-' + fa(cfg.skipSeconds) + '</button>';
            }
            ctrlHtml += '<button type="button" class="nias-ap-btn" data-act="toggle" aria-label="پخش/توقف">' + PLAY + '</button>';
            if (cfg.showSkip) {
                ctrlHtml += '<button type="button" class="nias-ap-skip" data-act="fwd" aria-label="' + fa(cfg.skipSeconds) + ' ثانیه جلو">+' + fa(cfg.skipSeconds) + '</button>';
            }
            if (cfg.showSpeed && cfg.speeds.length > 1) {
                ctrlHtml += '<button type="button" class="nias-ap-rate' + (initSpeed !== 1 ? ' on' : '') + '" data-act="rate" aria-label="سرعت پخش">' + fa(initSpeed) + '×</button>';
            }
            ctrlHtml += '</div>';

            box.innerHTML =
                ctrlHtml +
                '<div class="nias-ap-main">' +
                    '<div class="nias-ap-wave" role="slider" aria-label="نوار پخش صوت">' + bars + '</div>' +
                    (cfg.showTime ? '<div class="nias-ap-time"><span class="cur">۰:۰۰</span><span class="sep">/</span><span class="dur">۰:۰۰</span></div>' : '') +
                '</div>';

            var a = document.createElement('audio');
            a.preload = cfg.preload;
            a.setAttribute('controlsList', 'nodownload noremoteplayback');
            if (cfg.noDownload) {
                try { a.disableRemotePlayback = true; } catch (e) {}
            }
            a.src = src;
            a.playbackRate = initSpeed;
            box.appendChild(a);

            var btn = box.querySelector('[data-act="toggle"]');
            var backBtn = box.querySelector('[data-act="back"]');
            var fwdBtn = box.querySelector('[data-act="fwd"]');
            var rateBtn = box.querySelector('[data-act="rate"]');
            var wave = box.querySelector('.nias-ap-wave');
            var curEl = box.querySelector('.cur');
            var durEl = box.querySelector('.dur');
            var barEls = box.querySelectorAll('.nias-ap-bar');
            var maxReached = 0;

            function seekTo(target) {
                if (!a.duration) { return; }
                target = Math.max(0, Math.min(a.duration - 0.1, target));
                if (cfg.seekLock !== 'off' && target > maxReached + 0.5) {
                    target = maxReached;
                }
                try { a.currentTime = target; } catch (e) {}
                paint();
            }

            function paint() {
                var d = a.duration || 0, lit = d ? Math.round(a.currentTime / d * NB) : 0;
                if (a.currentTime > maxReached) { maxReached = a.currentTime; }
                for (var i = 0; i < barEls.length; i++) {
                    if ((i < lit) !== barEls[i].classList.contains('on')) {
                        barEls[i].classList.toggle('on', i < lit);
                    }
                }
                if (curEl) { curEl.textContent = fmt(a.currentTime); }
            }

            var retries = 0, resumeTime = 0, retryRate = 0;
            function playAudio() {
                var p = a.play();
                if (p && p.catch) { p.catch(function () { if (a.paused) { btn.innerHTML = PLAY; } }); }
            }
            btn.addEventListener('click', function () {
                if (!a.paused) { a.pause(); return; }
                if (a.error) { retries = 0; a.load(); }
                playAudio();
            });
            a.addEventListener('error', function () {
                btn.innerHTML = PLAY;
                if (!a.error || a.error.code !== 2 || !box.isConnected) { return; }
                resumeTime = a.currentTime || resumeTime;
                retryRate = a.playbackRate;
                if (a.paused || retries >= 2 || (cfg.pauseHidden && document.hidden)) { return; }
                retries++;
                a.load();
                playAudio();
            });
            if (backBtn) { backBtn.addEventListener('click', function () { seekTo(a.currentTime - cfg.skipSeconds); }); }
            if (fwdBtn) { fwdBtn.addEventListener('click', function () { seekTo(a.currentTime + cfg.skipSeconds); }); }
            if (rateBtn) {
                rateBtn.addEventListener('click', function () {
                    var idx = cfg.speeds.indexOf(a.playbackRate);
                    var next = cfg.speeds[(idx + 1) % cfg.speeds.length];
                    a.playbackRate = next;
                    rateBtn.textContent = fa(next) + '×';
                    rateBtn.classList.toggle('on', next !== 1);
                    if (cfg.remember) {
                        var p = readPrefs(); p.speed = next; writePrefs(p);
                    }
                });
            }
            a.addEventListener('ratechange', function () {
                if (a.playbackRate > cfg.maxSpeed + 0.01) {
                    a.playbackRate = cfg.maxSpeed;
                }
                if (rateBtn) {
                    rateBtn.textContent = fa(a.playbackRate) + '×';
                    rateBtn.classList.toggle('on', a.playbackRate !== 1);
                }
            });
            a.addEventListener('play', function () {
                if (a.playbackRate > cfg.maxSpeed + 0.01) { a.playbackRate = cfg.maxSpeed; }
                btn.innerHTML = PAUSE;
            });
            a.addEventListener('pause', function () { btn.innerHTML = PLAY; });
            a.addEventListener('loadedmetadata', function () {
                if (durEl) { durEl.textContent = fmt(a.duration); }
                a.playbackRate = retryRate || initSpeed;
                retryRate = 0;
                if (resumeTime) { seekTo(resumeTime); resumeTime = 0; }
                paint();
            });
            a.addEventListener('timeupdate', paint);
            a.addEventListener('ended', function () { btn.innerHTML = PLAY; paint(); });
            wave.addEventListener('click', function (ev) {
                if (!a.duration) { return; }
                var r = wave.getBoundingClientRect(), f = Math.max(0, Math.min(1, (ev.clientX - r.left) / r.width));
                seekTo(f * a.duration);
            });
            if (cfg.pauseHidden) {
                document.addEventListener('visibilitychange', function () {
                    if (document.hidden && !a.paused) { a.pause(); }
                });
            }
        }

        function scan(root) {
            var list = (root || document).querySelectorAll('.nias-ap[data-src]');
            for (var i = 0; i < list.length; i++) { build(list[i]); }
        }

        window.NiasAudio = { build: build, scan: scan };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () { scan(); });
        } else {
            scan();
        }
    })();
    </script>
    <?php
}

/**
 * Placeholder markup for one audio file, upgraded on the client.
 *
 * @param string $src   Audio file URL.
 * @param string $title Optional accessible title (unused visually for now).
 * @return string
 */
function nias_audio_player_html($src, $title = '')
{
    $src = trim((string) $src);
    if ($src === '') {
        return '';
    }
    nias_audio_player_assets();
    return '<div class="nias-ap" data-src="' . esc_url($src) . '"'
        . ($title !== '' ? ' data-title="' . esc_attr($title) . '"' : '')
        . '></div>';
}

/**
 * Print the Nias video player assets once per request.
 */
function nias_video_player_assets()
{
    static $printed = false;
    if ($printed) {
        return;
    }
    $printed = true;
    if (function_exists('nias_player_script_tags')) {
        nias_player_script_tags(); // site-wide player settings + nias-player.js
    }
    ?>
    <script>
    (function () {
        if (window._NiasVideoInit) { return; }
        window._NiasVideoInit = true;
        // Upgrade every .nias-vp-wrap placeholder with the Nias player
        // (mp4/webm/mov/mkv, HLS, DASH). Content added later (accordions,
        // AJAX) is picked up too.
        function initPlayers() { if (window.NiasPlayer) { window.NiasPlayer.scan(document); } }
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initPlayers);
        } else {
            initPlayers();
        }
        if (window.MutationObserver) {
            var t = null;
            new MutationObserver(function (list) {
                for (var i = 0; i < list.length; i++) {
                    if (list[i].addedNodes.length) { clearTimeout(t); t = setTimeout(initPlayers, 120); return; }
                }
            }).observe(document.documentElement, { childList: true, subtree: true });
        }
    })();
    </script>
    <style>
    .nias-vp-wrap { width: 100%; max-width: 720px; margin: 10px 0; border-radius: 12px; overflow: hidden; background: #000; }
    </style>
    <?php
}

/**
 * Placeholder markup for one video, upgraded on the client with the Nias player.
 *
 * @param string $src   Video file URL.
 * @return string
 */
function nias_video_player_html($src)
{
    $src = trim((string) $src);
    if ($src === '') {
        return '';
    }
    nias_video_player_assets();
    return '<div class="nias-vp-wrap" data-src="' . esc_url($src) . '"></div>';
}

/**
 * Register WordPress shortcode overrides so [video], [audio], and [embed]
 * containing direct media files always use our players instead of the
 * default MediaElement.js / oEmbed output.
 *
 * Runs at plugins_loaded (priority 1) so the overrides are in place before
 * Elementor or any other plugin processes content via do_shortcode().
 */
function _nias_register_shortcode_overrides()
{
    // Override [video …] shortcode with Plyr
    add_shortcode('video', function ($atts) {
        $atts = shortcode_atts([
            'src' => '', 'mp4' => '', 'm4v' => '', 'webm' => '', 'ogv' => '', 'mov' => '',
        ], (array) $atts, 'video');
        $url = '';
        foreach (['src', 'mp4', 'm4v', 'webm', 'ogv', 'mov'] as $k) {
            if (!empty($atts[$k])) { $url = $atts[$k]; break; }
        }
        if ($url === '') { return ''; }
        return nias_video_player_html($url);
    });

    // Override [audio …] shortcode with waveform player
    add_shortcode('audio', function ($atts) {
        $atts = shortcode_atts([
            'src' => '', 'mp3' => '', 'm4a' => '', 'wav' => '',
            'ogg' => '', 'oga' => '', 'aac' => '', 'flac' => '',
        ], (array) $atts, 'audio');
        $url = '';
        foreach (['src', 'mp3', 'm4a', 'wav', 'ogg', 'oga', 'aac', 'flac'] as $k) {
            if (!empty($atts[$k])) { $url = $atts[$k]; break; }
        }
        if ($url === '') { return ''; }
        return nias_audio_player_html($url);
    });

    // Intercept [embed]…[/embed] whose content is a direct video file URL.
    // WP_Embed::run_shortcode() converts [embed] tags before do_shortcode()
    // runs; it calls wp_oembed_get() which triggers pre_oembed_result first.
    add_filter('pre_oembed_result', function ($result, $url) {
        if ($result !== null) { return $result; }
        if (preg_match('/\.(mp4|m4v|webm|ogv|mov|m3u8)(\?.*)?$/i', $url)) {
            return nias_video_player_html($url);
        }
        return $result;
    }, 1, 2);

    // Fallback: WP_Embed turns unresolved URLs into plain <a> links via
    // embed_maybe_make_link — catch direct video URLs here too.
    add_filter('embed_maybe_make_link', function ($html, $url) {
        if (preg_match('/\.(mp4|m4v|webm|ogv|mov|m3u8)(\?.*)?$/i', $url)) {
            return nias_video_player_html($url);
        }
        return $html;
    }, 1, 2);

    // Also intercept the oembed_result filter (fires after a successful fetch).
    add_filter('oembed_result', function ($html, $url) {
        if (preg_match('/\.(mp4|m4v|webm|ogv|mov|m3u8)(\?.*)?$/i', $url)) {
            return nias_video_player_html($url);
        }
        return $html;
    }, 1, 2);
}
// Run as early as possible so overrides are in place when Elementor renders
add_action('plugins_loaded', '_nias_register_shortcode_overrides', 1);



/** Extract a URL from a shortcode attribute string. */
function _nias_attr_url($atts_str, $keys)
{
    foreach ((array) $keys as $k) {
        if (preg_match('/\b' . preg_quote($k, '/') . '\s*=\s*["\']([^"\']+)["\']/i', $atts_str, $m)) {
            return $m[1];
        }
    }
    return '';
}

/* ─────────────────── MAIN UPGRADE FUNCTION ──────────────────── */

/**
 * Convert all media references (shortcodes + HTML + bare URLs) into
 * beautiful Nias players. Must be called BEFORE do_shortcode().
 *
 * @param string $raw Raw content that may contain WP shortcodes.
 * @return string
 */
function nias_audio_upgrade_html($raw)
{
    $raw = (string) $raw;
    if ($raw === '') { return $raw; }

    // 0. [embed]…video_url…[/embed] wrapping a direct video file
    $raw = preg_replace_callback(
        '/\[embed\](.*?)\[\/embed\]/is',
        function ($m) {
            $url = trim(strip_tags($m[1]));
            if (preg_match('/\.(mp4|m4v|webm|ogv|mov|m3u8)(\?.*)?$/i', $url)) {
                return nias_video_player_html($url);
            }
            return $m[0]; // non-video embeds (YouTube/Aparat) → leave for WP
        },
        $raw
    );

    // 1. [video …] shortcode + optional [/video] → Plyr
    $raw = preg_replace_callback(
        '/\[video\b([^\]]*)\](?:\[\/video\])?/i',
        function ($m) {
            $url = _nias_attr_url($m[1], ['src', 'mp4', 'm4v', 'webm', 'ogv', 'mov']);
            return $url !== '' ? nias_video_player_html($url) : $m[0];
        },
        $raw
    );

    // 2. [audio …] shortcode + optional [/audio] → waveform
    $raw = preg_replace_callback(
        '/\[audio\b([^\]]*)\](?:\[\/audio\])?/i',
        function ($m) {
            $url = _nias_attr_url($m[1], ['src', 'mp3', 'm4a', 'wav', 'ogg', 'oga', 'aac', 'flac']);
            return $url !== '' ? nias_audio_player_html($url) : $m[0];
        },
        $raw
    );

    // 3. <audio …>…</audio> HTML blocks
    $raw = preg_replace_callback('/<audio\b[^>]*>.*?<\/audio>/is', function ($m) {
        if (preg_match('/<audio\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $m[0], $u)
            || preg_match('/<source\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $m[0], $u)) {
            return nias_audio_player_html($u[1]);
        }
        return $m[0];
    }, $raw);

    // 4. Bare video URL on its own line
    $raw = preg_replace_callback(
        '~(^|>|\n)(\s*)(https?://[^\s<"\']+\.(?:mp4|m4v|webm|ogv|mov|m3u8))(\?[^\s<"\']*)?(\s*)(?=<|\n|$)~i',
        function ($m) {
            $url = $m[3] . (isset($m[4]) ? $m[4] : '');
            return $m[1] . $m[2] . nias_video_player_html($url) . $m[5];
        },
        $raw
    );

    // 5. Bare audio URL on its own line
    $raw = preg_replace_callback(
        '~(^|>|\n)(\s*)(https?://[^\s<"\']+\.(?:mp3|wav|m4a|aac|oga|flac|opus))(\s*)(?=<|\n|$)~i',
        function ($m) {
            return $m[1] . $m[2] . nias_audio_player_html($m[3]) . $m[4];
        },
        $raw
    );

    // 6. <a href="…video…">…</a> links
    $raw = preg_replace_callback(
        '~<a\b[^>]*\bhref\s*=\s*["\']([^"\']+\.(?:mp4|m4v|webm|ogv|mov|m3u8)(?:\?[^"\']*)?)["\'][^>]*>.*?</a>~is',
        function ($m) { return nias_video_player_html($m[1]); },
        $raw
    );

    // 7. Already-rendered WP MediaElement [video] output → replace with Plyr.
    // This handles the case where Elementor has already run do_shortcode()
    // before we get the content, so [video] is already <div class="wp-video">.
    $raw = preg_replace_callback(
        '~<div\b[^>]*\bwp-video\b[^>]*>.*?<video\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\'][^>]*>.*?</div>~is',
        function ($m) { return nias_video_player_html($m[1]); },
        $raw
    );

    // 8. Already-rendered MediaElement <video> with a <source src="…"> inside
    // (but NOT our own nias-vp-wrap videos).
    $raw = preg_replace_callback(
        '~<video\b(?![^>]*class="[^"]*nias)[^>]*>.*?</video>~is',
        function ($m) {
            // src on the <video> tag itself, or on the first <source> inside.
            if (preg_match('~<video\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']~i', $m[0], $u)
                || preg_match('~<source\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']~i', $m[0], $u)) {
                return nias_video_player_html(html_entity_decode($u[1], ENT_QUOTES));
            }
            return $m[0];
        },
        $raw
    );

    return $raw;
}
