/* ============================================================================
 * Redwoods — site-wide login gate + per-user cloud sync.
 * Included on EVERY page. Blocks the page with a full-screen login until the
 * user signs in; the session cookie then carries across all pages.
 * On dashboards (window.RWD_PROJECT set) it also loads & auto-saves state.
 * If the API is unreachable, offers a local-only fallback so you're never
 * fully locked out. Depends on window.RWDState only on dashboards.
 * ==========================================================================*/
(function () {
  'use strict';
  var API = window.RWD_API || '/api/api.php';
  var PROJECT = window.RWD_PROJECT || null;
  var IS_DASH = !!PROJECT;
  var state = { loggedIn: false, username: null };
  var pushTimer = null, registerMode = false;

  function api(action, opts) {
    opts = opts || {};
    var url = API + '?action=' + encodeURIComponent(action);
    if (opts.query) {
      Object.keys(opts.query).forEach(function (k) {
        url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(opts.query[k]);
      });
    }
    return fetch(url, {
      method: opts.method || 'GET',
      headers: { 'Content-Type': 'application/json', 'X-RWD': '1' },
      credentials: 'same-origin',
      body: opts.body || null
    }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (j) {
        return { ok: r.ok, status: r.status, j: j };
      });
    });
  }
  function $(id) { return document.getElementById(id); }
  // Follow the Hub's light/dark choice (the sun button on Home and Projects); paper is the default.
  function isDark() { try { return localStorage.getItem('rwd-theme') === 'dark'; } catch (e) { return false; } }

  // ---------------------------------------------------------------- styles
  function injectStyles() {
    if ($('rwdg-style')) return;
    /* Same look as the Projects page: paper, ink, hairlines, slim text controls */
    var css =
      '#rwdg-gate,#rwdg-chip{--g-bg:#F2EFEA;--g-line:#D9D4CB;--g-ls:#B9B3A8;--g-ink:#161616;--g-ink2:#3B3A37;--g-ink3:#69655E;--g-err:#A3341F;' +
      'font-family:"Helvetica Neue",Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;font-weight:400;letter-spacing:normal;text-transform:none;line-height:1.45;}' +
      '#rwdg-gate.rwdg-dark,#rwdg-chip.rwdg-dark{--g-bg:#121211;--g-line:#2E2D2A;--g-ls:#47453F;--g-ink:#EDEAE4;--g-ink2:#BDB9B0;--g-ink3:#8E8A82;--g-err:#E58A76;}' +
      '#rwdg-gate{position:fixed;inset:0;z-index:2147483000;display:flex;flex-direction:column;overflow-y:auto;background:var(--g-bg);color:var(--g-ink);font-size:13.5px;text-align:left;}' +
      '#rwdg-gate *{box-sizing:border-box;}' +
      '#rwdg-bar{display:flex;align-items:center;gap:10px;flex:none;padding:10px max(40px,env(safe-area-inset-right,0px)) 10px max(40px,env(safe-area-inset-left,0px));border-bottom:1px solid var(--g-line);font-size:14px;font-weight:500;letter-spacing:-.025em;}' +
      '#rwdg-bar img{display:block;width:30px;height:30px;filter:invert(1);}' +
      '#rwdg-gate.rwdg-dark #rwdg-bar img{filter:none;}' +
      '#rwdg-card{width:100%;max-width:1280px;margin:0 auto;padding:clamp(36px,12vh,120px) max(40px,env(safe-area-inset-right,0px)) 60px max(40px,env(safe-area-inset-left,0px));animation:rwdgrise .55s cubic-bezier(.2,.7,.2,1) both;}' +
      '@keyframes rwdgrise{from{transform:translateY(8px);opacity:.001}to{transform:none;opacity:1}}' +
      '#rwdg-eyebrow{font-size:11.5px;font-weight:500;color:var(--g-ink3);}' +
      '#rwdg-title{margin-top:6px;font-size:44px;font-weight:500;letter-spacing:-.045em;line-height:1.05;}' +
      '#rwdg-sub{margin:8px 0 28px;font-size:15px;color:var(--g-ink2);letter-spacing:-.012em;max-width:56ch;}' +
      '#rwdg-form{max-width:380px;border-top:1px solid var(--g-ink);}' +
      '.rwdg-inp{display:block;width:100%;margin:0;padding:16px 0;border:0;border-bottom:1px solid var(--g-ls);border-radius:0;background:transparent;color:var(--g-ink);font-family:inherit;font-size:16px;font-weight:500;letter-spacing:-.02em;-webkit-appearance:none;appearance:none;box-shadow:none;}' +
      '.rwdg-inp::placeholder{color:var(--g-ink3);font-weight:400;opacity:1;}' +
      '.rwdg-inp:focus{outline:none;border-bottom-color:var(--g-ink);}' +
      '.rwdg-inp:-webkit-autofill{-webkit-text-fill-color:var(--g-ink);box-shadow:0 0 0 60px var(--g-bg) inset;caret-color:var(--g-ink);}' +
      '#rwdg-msg{font-size:12.5px;min-height:18px;margin:10px 0 12px;color:var(--g-err);}' +
      '#rwdg-go{display:flex;align-items:center;justify-content:space-between;width:100%;margin:0;padding:14px 16px;border:1px solid var(--g-ink);border-radius:0;background:var(--g-ink);color:var(--g-bg);font-family:inherit;font-size:13.5px;font-weight:500;letter-spacing:-.01em;cursor:pointer;transition:background .15s,color .15s;}' +
      '#rwdg-go::after{content:"";width:16px;height:16px;flex:none;background:currentColor;-webkit-mask:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27 fill=%27none%27 stroke=%27black%27 stroke-width=%271.3%27 stroke-linecap=%27round%27 stroke-linejoin=%27round%27%3E%3Cpath d=%27M5 12h14M13 6l6 6-6 6%27/%3E%3C/svg%3E") center/contain no-repeat;mask:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27 fill=%27none%27 stroke=%27black%27 stroke-width=%271.3%27 stroke-linecap=%27round%27 stroke-linejoin=%27round%27%3E%3Cpath d=%27M5 12h14M13 6l6 6-6 6%27/%3E%3C/svg%3E") center/contain no-repeat;transition:transform .2s;}' +
      '#rwdg-go:hover{background:transparent;color:var(--g-ink);}#rwdg-go:hover::after{transform:translateX(3px);}' +
      '#rwdg-go:focus-visible,#rwdg-toggle b:focus-visible,#rwdg-offline button:focus-visible{outline:2px solid var(--g-ink);outline-offset:2px;}' +
      '#rwdg-go:disabled{opacity:.5;cursor:default;}' +
      '#rwdg-toggle{margin-top:18px;font-size:12.5px;color:var(--g-ink3);}' +
      '#rwdg-toggle b{color:var(--g-ink);font-weight:500;cursor:pointer;border-bottom:1px solid var(--g-ink);padding-bottom:1px;}' +
      '#rwdg-offline{display:none;}' +
      '#rwdg-offline button{background:none;border:0;border-bottom:1px solid var(--g-ink);border-radius:0;padding:0 0 1px;color:var(--g-ink);font-family:inherit;font-size:12.5px;font-weight:500;cursor:pointer;}' +
      '#rwdg-spin{width:120px;height:1px;background:var(--g-line);position:relative;overflow:hidden;}' +
      '#rwdg-spin::after{content:"";position:absolute;inset:0;width:40%;background:var(--g-ink);animation:rwdgspin 1.1s ease-in-out infinite;}' +
      '@keyframes rwdgspin{from{transform:translateX(-100%)}to{transform:translateX(250%)}}' +
      '@media (max-width:700px){#rwdg-bar{padding-left:max(16px,env(safe-area-inset-left,0px));padding-right:max(16px,env(safe-area-inset-right,0px));}' +
      '#rwdg-card{padding:36px max(16px,env(safe-area-inset-right,0px)) 40px max(16px,env(safe-area-inset-left,0px));}#rwdg-title{font-size:36px;}#rwdg-form{max-width:none;}}' +
      '@media (prefers-reduced-motion:reduce){#rwdg-card,#rwdg-spin::after{animation:none;}}' +
      '#rwdg-chip{position:fixed;bottom:14px;right:14px;z-index:2147482000;font-size:12.5px;}' +
      '#rwdg-chip-btn{display:flex;align-items:center;gap:8px;background:var(--g-bg);color:var(--g-ink);border:1px solid var(--g-ls);border-radius:0;padding:8px 12px;font-family:inherit;font-size:12.5px;font-weight:500;cursor:pointer;}' +
      '#rwdg-chip-btn:hover{border-color:var(--g-ink);}' +
      '#rwdg-chip-dot{display:none;}' +
      '#rwdg-chip-menu{position:absolute;bottom:40px;right:0;background:var(--g-bg);color:var(--g-ink);border:1px solid var(--g-ink);border-radius:0;padding:4px 12px;display:none;min-width:170px;}' +
      '#rwdg-chip-menu .who{font-size:11.5px;color:var(--g-ink3);padding:8px 0 6px;}' +
      '#rwdg-chip-menu button{display:block;width:100%;text-align:left;background:none;border:0;border-top:1px solid var(--g-line);border-radius:0;padding:10px 0;font-family:inherit;font-size:12.5px;font-weight:500;color:var(--g-ink);cursor:pointer;}' +
      '#rwdg-chip-menu button:hover{color:var(--g-ink3);}';
    var s = document.createElement('style'); s.id = 'rwdg-style'; s.textContent = css;
    document.head.appendChild(s);
  }

  // ---------------------------------------------------------------- gate DOM
  function buildGate() {
    if ($('rwdg-gate')) return;
    var g = document.createElement('div'); g.id = 'rwdg-gate'; if (isDark()) g.className = 'rwdg-dark';
    g.innerHTML =
      '<div id="rwdg-bar"><img src="/assets/mark.png" alt="" width="30" height="30"><span>Redwoods Solutions</span></div>' +
      '<div id="rwdg-card" role="dialog" aria-modal="true" aria-label="Sign in">' +
        '<div id="rwdg-eyebrow">Redwoods Hub</div>' +
        '<div id="rwdg-title">Checking…</div>' +
        '<div id="rwdg-sub">Verifying your session.</div>' +
        '<div id="rwdg-spin"></div>' +
        '<div id="rwdg-form" style="display:none;">' +
          '<input id="rwdg-u" class="rwdg-inp" placeholder="Username" aria-label="Username" autocomplete="username" autocapitalize="none" spellcheck="false">' +
          '<input id="rwdg-p" class="rwdg-inp" type="password" placeholder="Password" aria-label="Password" autocomplete="current-password">' +
          '<input id="rwdg-code" class="rwdg-inp" placeholder="Signup code" aria-label="Signup code" style="display:none;">' +
          '<div id="rwdg-msg"></div>' +
          '<button id="rwdg-go">Sign in</button>' +
          '<div id="rwdg-toggle">New here? <b>Create an account</b></div>' +
        '</div>' +
        '<div id="rwdg-offline"><button>Continue offline (local only)</button></div>' +
      '</div>';
    document.body.appendChild(g);
    $('rwdg-toggle').querySelector('b').addEventListener('click', toggleMode);
    $('rwdg-go').addEventListener('click', submit);
    $('rwdg-u').addEventListener('keydown', function (e) { if (e.key === 'Enter') submit(); });
    $('rwdg-p').addEventListener('keydown', function (e) { if (e.key === 'Enter') submit(); });
    $('rwdg-code').addEventListener('keydown', function (e) { if (e.key === 'Enter') submit(); });
    $('rwdg-offline').querySelector('button').addEventListener('click', function () { hideGate(); });
  }
  function showForm(mode) {
    $('rwdg-spin').style.display = 'none';
    $('rwdg-form').style.display = 'block';
    $('rwdg-title').textContent = 'Sign in';
    $('rwdg-sub').textContent = 'This workspace is private. Sign in to continue.';
    if (mode === 'offline') {
      $('rwdg-sub').textContent = 'Couldn’t reach the server.';
      $('rwdg-form').style.display = 'none';
      $('rwdg-spin').style.display = 'none';
      $('rwdg-offline').style.display = 'block';
      $('rwdg-title').textContent = 'Server unavailable';
    }
  }
  function toggleMode() {
    registerMode = !registerMode;
    $('rwdg-title').textContent = registerMode ? 'Create account' : 'Sign in';
    $('rwdg-code').style.display = registerMode ? 'block' : 'none';
    $('rwdg-go').textContent = registerMode ? 'Create account' : 'Sign in';
    $('rwdg-toggle').innerHTML = registerMode ? 'Have an account? <b>Sign in</b>' : 'New here? <b>Create an account</b>';
    $('rwdg-toggle').querySelector('b').addEventListener('click', toggleMode);
    $('rwdg-p').setAttribute('autocomplete', registerMode ? 'new-password' : 'current-password');
    msg('');
  }
  function msg(t) { var m = $('rwdg-msg'); if (m) m.textContent = t || ''; }

  function submit() {
    var u = ($('rwdg-u').value || '').trim(), p = $('rwdg-p').value || '', code = ($('rwdg-code').value || '').trim();
    if (!u || !p) { msg('Enter a username and password.'); return; }
    $('rwdg-go').disabled = true; msg('');
    var action = registerMode ? 'register' : 'login';
    var payload = registerMode ? { username: u, password: p, code: code } : { username: u, password: p };
    api(action, { method: 'POST', body: JSON.stringify(payload) }).then(function (res) {
      $('rwdg-go').disabled = false;
      if (res.ok && res.j && res.j.ok) { onAuthed(res.j.username); }
      else { msg((res.j && res.j.error) || 'Something went wrong.'); }
    }).catch(function () { $('rwdg-go').disabled = false; msg('Could not reach the server.'); });
  }

  function hideGate() { var g = $('rwdg-gate'); if (g) g.parentNode.removeChild(g); }

  // Remember that this browser was signed in, so moving between pages does not flash the sign-in screen
  // while the session is re-checked. It is only a hint: the server still decides.
  function hint(on) { try { if (on) localStorage.setItem('rwd-signed', '1'); else localStorage.removeItem('rwd-signed'); } catch (e) {} }
  function hinted() { try { return localStorage.getItem('rwd-signed') === '1'; } catch (e) { return false; } }

  function onAuthed(username) {
    state.loggedIn = true; state.username = username; hint(true);
    hideGate();
    buildChip();
    if (IS_DASH) { loadCloud(); wireAutosave(); }
  }

  // ---------------------------------------------------------------- account chip
  function buildChip() {
    if ($('rwdg-chip')) { updateChip(); return; }
    var c = document.createElement('div'); c.id = 'rwdg-chip'; if (isDark()) c.className = 'rwdg-dark';
    c.innerHTML =
      '<button id="rwdg-chip-btn"><span id="rwdg-chip-dot"></span><span id="rwdg-chip-name"></span></button>' +
      '<div id="rwdg-chip-menu"><div class="who" id="rwdg-chip-who"></div>' +
      (IS_DASH ? '<button id="rwdg-chip-save">Save to cloud now</button>' : '') +
      '<button id="rwdg-chip-logout">Sign out</button></div>';
    document.body.appendChild(c);
    $('rwdg-chip-btn').addEventListener('click', function () {
      var m = $('rwdg-chip-menu'); m.style.display = m.style.display === 'block' ? 'none' : 'block';
    });
    $('rwdg-chip-logout').addEventListener('click', logout);
    if ($('rwdg-chip-save')) $('rwdg-chip-save').addEventListener('click', function () { pushCloud(false); $('rwdg-chip-menu').style.display = 'none'; });
    document.addEventListener('click', function (e) {
      if (!e.target.closest || !e.target.closest('#rwdg-chip')) { var m = $('rwdg-chip-menu'); if (m) m.style.display = 'none'; }
    });
    updateChip();
  }
  function updateChip(status) {
    var n = $('rwdg-chip-name'), w = $('rwdg-chip-who');
    if (n) n.textContent = '☁ ' + state.username + (status ? ' · ' + status : '');
    if (w) w.textContent = 'Signed in as ' + state.username;
  }

  function logout() {
    hint(false);
    api('logout', { method: 'POST' }).then(function () { location.reload(); })
      .catch(function () { location.reload(); });
  }

  // ---------------------------------------------------------------- cloud state (dashboards)
  function loadCloud() {
    updateChip('loading…');
    api('load', { query: { project: PROJECT } }).then(function (res) {
      if (res.ok && res.j && res.j.ok) {
        if (res.j.data && window.RWDState && window.RWDState.apply) {
          try { window.RWDState.apply(res.j.data); } catch (e) {}
          updateChip('synced');
        } else { pushCloud(true); }
      }
      setTimeout(function () { updateChip(); }, 1500);
    }).catch(function () { updateChip(); });
  }
  function pushCloud(silent) {
    if (!state.loggedIn || !window.RWDState || !window.RWDState.read) return;
    if (!silent) updateChip('saving…');
    var data = window.RWDState.read();
    api('save', { method: 'POST', body: JSON.stringify({ project: PROJECT, data: data }) }).then(function (res) {
      if (res.ok && res.j && res.j.ok) updateChip('synced');
      else if (res.status === 401) location.reload();
      else updateChip('sync error');
      setTimeout(function () { updateChip(); }, 1500);
    }).catch(function () { updateChip('offline'); });
  }
  function schedulePush() { if (!state.loggedIn) return; clearTimeout(pushTimer); pushTimer = setTimeout(function () { pushCloud(false); }, 1500); }
  function wireAutosave() {
    document.addEventListener('input', schedulePush, true);
    document.addEventListener('change', schedulePush, true);
    document.addEventListener('click', function (e) { if (e.target && e.target.closest && e.target.closest('#rwdg-chip')) return; schedulePush(); }, true);
  }

  // ---------------------------------------------------------------- init
  function init() {
    injectStyles();
    if (!hinted()) buildGate();
    api('me').then(function (res) {
      if (res.j && typeof res.j.loggedIn !== 'undefined') {
        if (res.j.loggedIn) { onAuthed(res.j.username); }
        else { hint(false); buildGate(); showForm('login'); }
      } else {
        // API reachable but unexpected response, or not configured → offer offline escape
        buildGate(); showForm('offline');
      }
    }).catch(function () { buildGate(); showForm('offline'); });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
