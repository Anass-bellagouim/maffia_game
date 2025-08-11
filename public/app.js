let state = null;
let gameId = null, playerId = null, token = null, gameCode = null;
let poller = null;

const $ = sel => document.querySelector(sel);
const el = (tag, cls, text) => {
  const e = document.createElement(tag);
  if (cls) e.className = cls;
  if (text !== undefined) e.textContent = text;
  return e;
};

async function post(action, data) {
  const body = new URLSearchParams({ action, ...data });
  const res = await fetch(API_BASE, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body
  });
  return res.json();
}
async function get(action, data) {
  const qs = new URLSearchParams({ action, ...data });
  const res = await fetch(API_BASE + '?' + qs.toString());
  return res.json();
}

function initials(name) { return (name || '?').trim().charAt(0).toUpperCase(); }
function splitInTwo(arr) { const mid = Math.ceil(arr.length / 2); return [arr.slice(0, mid), arr.slice(mid)]; }

function render() {
  if (!state) return;
  $('#game-code').textContent = state.game.code;
  $('#phase').innerHTML = state.game.phase === 'night' ? 'ليل 🌙' :
                          state.game.phase === 'day' ? 'نهار ☀️' :
                          state.game.phase === 'ended' ? 'انتهت 🏁' : 'انتظار ⏳';
  $('#day').textContent = state.game.day_number;

  const isWaiting = state.game.phase === 'waiting';
  $('#host-controls').style.display = (state.you.is_host && isWaiting) ? 'block' : 'none';

  $('#narrator').textContent = state.narrator || '...';

  const [left, right] = splitInTwo(state.players);
  const leftCol = $('#col-left'); leftCol.innerHTML = '';
  const rightCol = $('#col-right'); rightCol.innerHTML = '';
  const addPlayer = (parent, p) => {
    const row = el('div', 'player' + (p.id === state.you.id ? ' me' : '') + (!p.is_alive ? ' dead' : ''));
    const av = el('div', 'avatar', initials(p.name));
    const info = el('div', 'info');
    const name = el('div', 'name', p.name);
    const badge = el('span', 'badge', p.is_alive ? 'حي' : 'ميت');
    info.appendChild(name);
    row.appendChild(av);
    row.appendChild(info);
    row.appendChild(badge);
    parent.appendChild(row);
  };
  left.forEach(p => addPlayer(leftCol, p));
  right.forEach(p => addPlayer(rightCol, p));

  // Private messages
  const priv = $('#private'); priv.innerHTML = '';
  if (state.private_messages && state.private_messages.length) {
    const title = el('div', null, 'رسائل خاصة:');
    priv.appendChild(title);
    state.private_messages.forEach(m => {
      const line = el('div', null, '• ' + m.message);
      priv.appendChild(line);
    });
  }

  renderActions();
}

function renderActions() {
  const box = $('#actions');
  box.innerHTML = '';
  if (!state) return;

  const phase = state.game.phase;
  const alive = state.you.is_alive;
  const day = state.game.day_number;

  if (state.game.winner !== 'none' || phase === 'ended') {
    box.innerHTML = '<h3>اللعبة انتهت 🏁</h3>';
    return;
  }
  if (!alive) {
    box.innerHTML = '<h3>أنت ميت 💀</h3>';
    return;
  }

  const header = el('h3', null, 'لوحة الأفعال');
  box.appendChild(header);

  if (phase === 'waiting') {
    box.appendChild(el('div', null, state.you.is_host ? 'اضغط "بدء اللعبة" لتوزيع الأدوار' : 'بانتظار المضيف لبدء اللعبة...'));
    return;
  }

  if (phase === 'night') {
    if (day === 1) {
      box.appendChild(el('div', null, 'الليلة الأولى: لا تحركات. كل واحد عرف دوره فقط.'));
      if (state.you.is_host) {
        const info = el('div', null, 'هذا الزر يظهر للمضيف فقط.');
        const btn = el('button', 'primary', 'بدء النهار');
        btn.onclick = async () => {
          btn.disabled = true;
          const r = await post('advance_day1', { game_id: gameId, player_id: playerId, token });
          if (r.error) { alert(r.error); btn.disabled = false; }
          else { await refresh(); }
        };
        box.appendChild(info);
        box.appendChild(btn);
      }
      return;
    }
    const role = state.you.role;
    const submitted = state.actions.night_submitted;
    const targets = state.actions.allowed_targets || [];

    if (role === 'citizen') {
      box.appendChild(el('div', null, 'لا دور لك في الليل.'));
      return;
    }
    const title = el('div', null,
      role === 'mafia' ? 'اختر ضحية' :
      role === 'doctor' ? 'اختر لاعباً لحمايته' :
      'اختر لاعباً للتحقق منه'
    );
    box.appendChild(title);

    const list = el('div', 'targets');
    if (!targets.length) list.textContent = 'لا أهداف متاحة.';
    targets.forEach(id => {
      const p = state.players.find(x => x.id === id);
      const btn = el('button', 'target', p.name);
      btn.onclick = async () => {
        btn.disabled = true;
        await post('submit_night_action', { game_id: gameId, player_id: playerId, token, target_id: id });
        await refresh();
      };
      if (submitted) btn.disabled = true;
      list.appendChild(btn);
    });
    box.appendChild(list);

    if (submitted) box.appendChild(el('div', null, 'تم إرسال اختيارك. بانتظار بقية اللاعبين...'));
    return;
  }

  if (phase === 'day') {
    const voted = state.actions.day_voted;
    const targets = state.actions.allowed_targets || [];
    const hint = (day === 1) ? 'هذا اليوم للاشتباه فقط (لا إقصاء).' : 'صوّت على لاعب لإقصائه:';
    box.appendChild(el('div', null, hint));
    const list = el('div', 'targets');
    targets.forEach(id => {
      const p = state.players.find(x => x.id === id);
      const btn = el('button', 'target', p.name);
      btn.onclick = async () => {
        btn.disabled = true;
        await post('submit_vote', { game_id: gameId, player_id: playerId, token, target_id: id });
        await refresh();
      };
      if (voted) btn.disabled = true;
      list.appendChild(btn);
    });
    box.appendChild(list);
    if (voted) box.appendChild(el('div', null, 'تم تسجيل صوتك. بانتظار بقية اللاعبين...'));
  }
}

async function refresh() {
  if (!gameId) return;
  const res = await get('get_state', { game_id: gameId, player_id: playerId, token });
  state = res;
  render();
}

function startPolling() {
  if (poller) clearInterval(poller);
  poller = setInterval(refresh, 1500);
}

document.addEventListener('DOMContentLoaded', () => {
  $('#btn-create').onclick = async () => {
    const name = $('#create-name').value.trim();
    if (!name) return alert('أدخل اسمك');
    const res = await post('create_game', { name });
    if (res.error) return alert(res.error);
    gameId = res.game_id; playerId = res.player_id; token = res.token; gameCode = res.code;
    $('#auth').style.display = 'none';
    $('#game').style.display = 'block';
    $('#game-code').textContent = gameCode;
    $('#btn-start').onclick = async () => {
      const r = await post('start_game', { game_id: gameId, player_id: playerId, token });
      if (r.error) alert(r.error); else refresh();
    };
    await refresh();
    startPolling();
  };

  $('#btn-join').onclick = async () => {
    const code = $('#join-code').value.trim().toUpperCase();
    const name = $('#join-name').value.trim();
    if (!code || !name) return alert('أدخل رمز الغرفة واسمك');
    const res = await post('join_game', { code, name });
    if (res.error) return alert(res.error);
    gameId = res.game_id; playerId = res.player_id; token = res.token; gameCode = res.code;
    $('#auth').style.display = 'none';
    $('#game').style.display = 'block';
    $('#game-code').textContent = gameCode;
    $('#btn-start').onclick = async () => {
      const r = await post('start_game', { game_id: gameId, player_id: playerId, token });
      if (r.error) alert(r.error); else refresh();
    };
    await refresh();
    startPolling();
  };
});
