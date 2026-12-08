/* Aurora TV — upload page logic (no dependencies) */
(() => {
  // El servicio de códigos puede estar en este mismo dominio (PHP/Node) o en el sitio
  // público de GitHub Pages apuntando al dominio real.
  const API_BASE = (window.AURORA_API_BASE || '').replace(/\/$/, '') ||
    (location.hostname.endsWith('.github.io') ? 'https://auroratv.acortador.vip' : '');
  const api = (path) => API_BASE + path;

  const $ = (sel) => document.querySelector(sel);
  const codeInput = $('#code');
  const codeBtn = $('#code-btn');
  const codeError = $('#code-error');
  const formError = $('#form-error');
  const stepCode = $('#step-code');
  const stepForm = $('#step-form');
  const stepDone = $('#step-done');
  const linkedCode = $('#linked-code');
  const ttlLabel = $('#ttl');
  const sendBtn = $('#send');

  let code = '';
  let ttlTimer = null;

  // ---------------------------------------------------------------- helpers
  const show = (el, on = true) => { el.hidden = !on; };

  function fail(el, msg) {
    el.textContent = msg;
    show(el, true);
  }
  function clearErrors() {
    show(codeError, false);
    show(formError, false);
  }

  function normaliseCode(raw) {
    return (raw || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 6);
  }

  // ---------------------------------------------------------------- step 1
  codeInput.addEventListener('input', () => {
    const clean = normaliseCode(codeInput.value);
    if (clean !== codeInput.value) codeInput.value = clean;
    clearErrors();
    if (clean.length === 6) codeBtn.focus();
  });

  codeInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); checkCode(); }
  });

  codeBtn.addEventListener('click', checkCode);

  async function checkCode() {
    clearErrors();
    const value = normaliseCode(codeInput.value);
    if (value.length !== 6) { fail(codeError, 'El código tiene 6 caracteres.'); return; }
    codeBtn.disabled = true;
    codeBtn.textContent = 'Comprobando…';
    try {
      const res = await fetch(api(`/api/session/${value}`));
      if (res.status === 404) { fail(codeError, 'Código caducado o inexistente. Genera uno nuevo en la TV.'); return; }
      if (!res.ok) { fail(codeError, 'No se pudo comprobar el código. Inténtalo de nuevo.'); return; }
      const data = await res.json();
      if (data.status === 'ready') {
        fail(codeError, 'Ese código ya tiene una lista asignada.');
        return;
      }
      code = value;
      enterForm(data.expiresIn);
    } catch {
      fail(codeError, 'Sin conexión con el servicio. Revisa tu red.');
    } finally {
      codeBtn.disabled = false;
      codeBtn.textContent = 'Continuar';
    }
  }

  // ---------------------------------------------------------------- step 2
  function enterForm(expiresIn) {
    linkedCode.textContent = code;
    show(stepCode, false);
    show(stepForm, true);
    startTtl(expiresIn || 900);
    const first = document.querySelector('#f-xtream input[name=host]');
    if (first && window.matchMedia('(min-width: 640px)').matches) first.focus();
  }

  function startTtl(seconds) {
    clearInterval(ttlTimer);
    let left = seconds;
    ttlLabel.textContent = Math.max(0, Math.round(left / 60));
    ttlTimer = setInterval(() => {
      left -= 1;
      ttlLabel.textContent = Math.max(0, Math.round(left / 60));
      if (left <= 0) {
        clearInterval(ttlTimer);
        fail(formError, 'El código ha caducado. Vuelve a la TV y genera uno nuevo.');
        sendBtn.disabled = true;
      }
    }, 1000);
  }

  document.querySelectorAll('.tab').forEach((tab) => {
    tab.addEventListener('click', () => {
      document.querySelectorAll('.tab').forEach((t) => t.classList.toggle('active', t === tab));
      const target = tab.dataset.tab;
      show($('#f-xtream'), target === 'xtream');
      show($('#f-m3u'), target === 'm3u');
      clearErrors();
    });
  });

  // Accept pasted get.php links: split host/user/pass automatically.
  const hostInput = document.querySelector('#f-xtream input[name=host]');
  hostInput.addEventListener('paste', () => {
    setTimeout(() => {
      try {
        const v = hostInput.value.trim();
        if (!v.includes('username=')) return;
        const u = new URL(v.startsWith('http') ? v : 'http://' + v);
        const user = u.searchParams.get('username');
        const pass = u.searchParams.get('password');
        if (user) {
          hostInput.value = u.origin + u.pathname.replace(/\/?(get|panel_api|player_api)\.php$/i, '');
          document.querySelector('#f-xtream input[name=username]').value = user;
          if (pass) document.querySelector('#f-xtream input[name=password]').value = pass;
        }
      } catch { /* ignore */ }
    }, 30);
  });

  sendBtn.addEventListener('click', submit);

  async function submit() {
    clearErrors();
    const xtreamVisible = !$('#f-xtream').hidden;
    let payload;
    if (xtreamVisible) {
      const host = hostInput.value.trim();
      const username = document.querySelector('#f-xtream input[name=username]').value.trim();
      const password = document.querySelector('#f-xtream input[name=password]').value;
      if (!host) return fail(formError, 'Escribe el servidor, por ejemplo http://miservidor.com:8080');
      if (!username) return fail(formError, 'Escribe tu usuario de Xtream.');
      payload = { type: 'xtream', host, username, password };
    } else {
      const url = document.querySelector('#f-m3u input[name=url]').value.trim();
      const name = document.querySelector('#f-m3u input[name=name]').value.trim();
      if (!/^https?:\/\//i.test(url)) return fail(formError, 'El enlace M3U debe empezar por http:// o https://');
      payload = { type: 'm3u', url, name };
    }

    sendBtn.disabled = true;
    sendBtn.textContent = 'Enviando…';
    try {
      const res = await fetch(api(`/api/session/${code}`), {
        method: 'PUT',
        headers: { 'content-type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        fail(formError, data.error || 'No se pudo enviar. Inténtalo de nuevo.');
        return;
      }
      clearInterval(ttlTimer);
      show(stepForm, false);
      show(stepDone, true);
      if (navigator.vibrate) navigator.vibrate(30);
    } catch {
      fail(formError, 'Sin conexión con el servicio. Revisa tu red.');
    } finally {
      sendBtn.disabled = false;
      sendBtn.textContent = 'Enviar a la TV';
    }
  }

  $('#again').addEventListener('click', () => {
    show(stepDone, false);
    show(stepCode, true);
    show(stepForm, false);
    codeInput.value = '';
    code = '';
    clearErrors();
    document.querySelectorAll('form').forEach((f) => f.reset());
    codeInput.focus();
  });

  // ---------------------------------------------------------------- deep link ?code=ABC123
  const params = new URLSearchParams(location.search);
  const preset = normaliseCode(params.get('code') || '');
  if (preset.length === 6) {
    codeInput.value = preset;
    checkCode();
  } else {
    codeInput.focus();
  }
})();
