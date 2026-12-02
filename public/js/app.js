(() => {
  const { createApp } = Vue;

  // Холст всегда 800x600 «внутри»; координаты штрихов передаются долями 0..1,
  // поэтому рисунок одинаково выглядит на любом размере экрана.
  let allOps = [];      // штрихи текущего хода (для перерисовки)
  let drawBuf = [];     // штрихи, ещё не отправленные на сервер
  let lastPt = null;
  let drawing = false;
  let cfgReady = Promise.resolve();   // ждём порт WebSocket с сервера перед подключением

  const load = (k, d) => { try { return JSON.parse(localStorage.getItem(k)) ?? d; } catch (e) { return d; } };

  createApp({
    data() {
      return {
        view: 'home', authTab: 'guest',
        f: { guest: localStorage.getItem('croc_nick') || '', login: '', pass: '', regLogin: '', regName: '', regPass: '' },
        token: localStorage.getItem('croc_token') || '', user: load('croc_user', null),
        ws: null, wsReady: false, wsPort: 8081,
        rooms: [], joinCode: '', createPublic: false,
        pendingRoom: ((location.hash.match(/room=([A-Za-z0-9]+)/) || [])[1] || '').toUpperCase(),
        room: null, chat: [], chatText: '', left: 0, choose: null, tab: 'chat',
        draft: { rounds: 3, time: 100, max: 10, hints: 2, setId: 0, public: false },
        decks: [], deckEdit: null, profile: null, adminUsers: [], adminQ: '',
        colors: ['#10231F', '#6B7280', '#E4572E', '#F59E0B', '#FFC53D', '#84CC16', '#1F7A5C', '#0EA5E9', '#3E5BDE', '#8B5CF6', '#EC4899', '#8B5A2B'],
        sizes: [4, 10, 22],
        tool: { color: '#10231F', size: 10 }, eraser: false,
        toastText: '', toastTimer: null,
      };
    },

    computed: {
      isAdmin() { return !!this.user && this.user.role === 'admin'; },
      isRegistered() { return !!this.user && !this.user.guest; },
      isOwner() { return !!this.room && this.room.owner === this.room.me; },
      isDrawer() { return !!this.room && this.room.drawer === this.room.me; },
      inGame() { return !!this.room && ['choosing', 'drawing', 'turnEnd'].includes(this.room.state); },
      sortedPlayers() { return this.room ? [...this.room.players].sort((a, b) => b.score - a.score) : []; },
      connectedCount() { return this.room ? this.room.players.filter(p => p.connected).length : 0; },
      gainers() { return this.room ? this.room.players.filter(p => p.gain > 0) : []; },
      drawerName() { const p = this.room && this.room.players.find(x => x.id === this.room.drawer); return p ? p.name : ''; },
      tiles() {
        if (!this.room) return [];
        return this.room.word ? Array.from(this.room.word) : this.room.mask;
      },
      pct() { return this.room && this.room.total ? Math.max(0, Math.min(100, this.left / this.room.total * 100)) : 0; },
      canChat() { return !(this.isDrawer && this.room.state === 'drawing'); },
      inviteLink() { return this.room ? location.origin + location.pathname + '#room=' + this.room.code : ''; },
    },

    methods: {
      // ---------- служебное ----------
      say(msg) {
        this.toastText = msg;
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => (this.toastText = ''), 3500);
      },
      fmt(s) { s = Math.max(0, s | 0); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); },
      async api(path, method = 'GET', body) {
        const r = await fetch('/api/' + path, {
          method,
          headers: { 'Content-Type': 'application/json', ...(this.token ? { Authorization: 'Bearer ' + this.token } : {}) },
          body: body ? JSON.stringify(body) : undefined,
        });
        let d = {};
        try { d = await r.json(); } catch (e) { /* пустой ответ */ }
        if (!r.ok) {
          if (r.status === 401 && this.token) this.logout();
          throw new Error(d.error || 'Ошибка запроса');
        }
        return d;
      },
      go(v) {
        this.view = v;
        if (v === 'home') this.send('list_rooms');
        if (v === 'profile') this.loadProfile();
        if (v === 'decks') { this.deckEdit = null; this.loadDecks(); }
        if (v === 'admin') this.loadUsers();
      },

      // ---------- вход ----------
      setAuth(d) {
        this.token = d.token; this.user = d.user;
        localStorage.setItem('croc_token', d.token);
        localStorage.setItem('croc_user', JSON.stringify(d.user));
        this.view = 'home';
        this.connect();
      },
      async guestLogin() {
        try { localStorage.setItem('croc_nick', this.f.guest); this.setAuth(await this.api('guest', 'POST', { name: this.f.guest })); }
        catch (e) { this.say(e.message); }
      },
      async login() {
        try { this.setAuth(await this.api('login', 'POST', { username: this.f.login, password: this.f.pass })); }
        catch (e) { this.say(e.message); }
      },
      async register() {
        try { this.setAuth(await this.api('register', 'POST', { username: this.f.regLogin, password: this.f.regPass, name: this.f.regName })); }
        catch (e) { this.say(e.message); }
      },
      logout() {
        localStorage.removeItem('croc_token'); localStorage.removeItem('croc_user');
        this.token = ''; this.user = null; this.room = null; this.view = 'home'; this.wsReady = false;
        if (this.ws) { const w = this.ws; this.ws = null; w.close(); }
        history.replaceState(null, '', location.pathname);
      },

      // ---------- WebSocket ----------
      async connect() {
        await cfgReady;
        if (!this.token || (this.ws && this.ws.readyState <= 1)) return;
        const proto = location.protocol === 'https:' ? 'wss' : 'ws';
        // за прокси (Caddy) сайт открыт на стандартном порту, и WebSocket идёт по тому же адресу на /ws;
        // при прямом доступе (http://IP:8080) подключаемся к отдельному порту WebSocket
        const url = location.port ? `${proto}://${location.hostname}:${this.wsPort}` : `${proto}://${location.host}/ws`;
        const ws = new WebSocket(url);
        this.ws = ws;
        ws.onopen = () => ws.send(JSON.stringify({ type: 'auth', token: this.token }));
        ws.onmessage = e => this.handle(JSON.parse(e.data));
        ws.onclose = () => {
          if (this.ws !== ws) return;
          this.ws = null; this.wsReady = false;
          if (this.token) setTimeout(() => this.connect(), 1500);   // автопереподключение
        };
      },
      send(type, o = {}) {
        if (this.ws && this.ws.readyState === 1) this.ws.send(JSON.stringify({ type, ...o }));
      },
      handle(m) {
        switch (m.type) {
          case 'authed':
            this.wsReady = true;
            if (this.room) this.send('join_room', { code: this.room.code });          // вернуться после обрыва
            else if (this.pendingRoom) { this.send('join_room', { code: this.pendingRoom }); this.pendingRoom = ''; }
            else this.send('list_rooms');
            break;
          case 'auth_fail': this.logout(); this.say('Войдите заново'); break;
          case 'error':
            this.say(m.message);
            if (m.code === 'no_room') { this.room = null; this.view = 'home'; history.replaceState(null, '', location.pathname); this.send('list_rooms'); }
            break;
          case 'rooms': this.rooms = m.rooms; break;
          case 'room': {
            const first = !this.room || this.room.code !== m.code;
            this.room = m; this.view = 'room'; this.left = m.left;
            this.draft = { rounds: m.settings.rounds, time: m.settings.time, max: m.settings.max, hints: m.settings.hints, setId: m.settings.setId, public: m.public };
            if (m.state !== 'choosing') this.choose = null;
            if (first) {
              this.chat = []; this.tab = 'chat'; this.loadDecks();
              history.replaceState(null, '', '#room=' + m.code);
            }
            break;
          }
          case 'sync':
            allOps = m.ops || [];
            this.chat = m.chat || [];
            this.$nextTick(() => { this.redraw(); this.scrollLog(); });
            break;
          case 'chat':
            this.chat.push(m);
            if (this.chat.length > 150) this.chat.shift();
            this.$nextTick(this.scrollLog);
            break;
          case 'draw': for (const o of m.ops) { allOps.push(o); this.paint(o); } break;
          case 'clear': allOps = []; this.wipe(); break;
          case 'tick': this.left = m.left; break;
          case 'mask': if (this.room) this.room.mask = m.mask; break;
          case 'choose': this.choose = m; break;
          case 'kicked':
            this.room = null; this.view = 'home'; this.say(m.reason);
            history.replaceState(null, '', location.pathname); this.send('list_rooms');
            break;
        }
      },

      // ---------- комната ----------
      joinByCode() { if (this.joinCode) this.send('join_room', { code: this.joinCode }); },
      leaveRoom() {
        this.send('leave'); this.room = null; this.view = 'home';
        history.replaceState(null, '', location.pathname); this.send('list_rooms');
      },
      sendSettings() {
        const d = this.draft;
        this.send('settings', { settings: { rounds: d.rounds, time: d.time, max: d.max, hints: d.hints, setId: d.setId, public: d.public } });
      },
      pick(i) { this.send('pick', { i }); this.choose = null; },
      kick(p, ban) { if (confirm((ban ? 'Забанить' : 'Исключить') + ' игрока ' + p.name + '?')) this.send('kick', { id: p.id, ban }); },
      sendChat() {
        const t = this.chatText.trim();
        if (t) this.send('chat', { text: t });
        this.chatText = '';
      },
      scrollLog() { const l = this.$refs.log; if (l) l.scrollTop = l.scrollHeight; },
      async copyInvite() {
        try {
          if (navigator.clipboard && window.isSecureContext) await navigator.clipboard.writeText(this.inviteLink);
          else { const i = document.getElementById('inv'); i.select(); document.execCommand('copy'); }
          this.say('Ссылка скопирована');
        } catch (e) { this.say('Выделите ссылку и скопируйте вручную'); }
      },

      // ---------- холст ----------
      wipe() {
        const cv = this.$refs.cv; if (!cv) return;
        const ctx = cv.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, cv.width, cv.height);
      },
      paint(o) {
        const cv = this.$refs.cv; if (!cv) return;
        const ctx = cv.getContext('2d');
        ctx.strokeStyle = o[4]; ctx.lineWidth = o[5]; ctx.lineCap = 'round'; ctx.lineJoin = 'round';
        ctx.beginPath(); ctx.moveTo(o[0] * cv.width, o[1] * cv.height); ctx.lineTo(o[2] * cv.width + 0.01, o[3] * cv.height); ctx.stroke();
      },
      redraw() { this.wipe(); allOps.forEach(o => this.paint(o)); },
      pt(e) {
        const r = this.$refs.cv.getBoundingClientRect();
        if (!r.width || !r.height) return [0, 0];
        return [Math.min(1, Math.max(0, (e.clientX - r.left) / r.width)), Math.min(1, Math.max(0, (e.clientY - r.top) / r.height))];
      },
      canDraw() { return this.isDrawer && this.room.state === 'drawing'; },
      seg(a, b) {
        const o = [+a[0].toFixed(4), +a[1].toFixed(4), +b[0].toFixed(4), +b[1].toFixed(4), this.eraser ? '#ffffff' : this.tool.color, this.tool.size];
        this.paint(o); allOps.push(o); drawBuf.push(o);
      },
      penDown(e) {
        if (!this.canDraw()) return;
        if (e.target.setPointerCapture) e.target.setPointerCapture(e.pointerId);
        drawing = true; lastPt = this.pt(e); this.seg(lastPt, lastPt);
      },
      penMove(e) {
        if (!drawing) return;
        const p = this.pt(e); this.seg(lastPt, p); lastPt = p;
      },
      penUp() { drawing = false; },
      clearBoard() { allOps = []; this.wipe(); this.send('clear'); },

      // ---------- наборы слов ----------
      async loadDecks() { try { this.decks = (await this.api('wordsets')).sets; } catch (e) { /* не критично */ } },
      newDeck() { this.deckEdit = { id: 0, name: '', lang: 'ru', text: '', public: false, system: false }; },
      async editDeck(id) {
        try {
          const d = await this.api('wordsets/' + id);
          this.deckEdit = { id, name: d.set.name, lang: d.set.lang, public: d.set.public, system: d.set.system, text: d.words.join('\n') };
        } catch (e) { this.say(e.message); }
      },
      async saveDeck() {
        const d = this.deckEdit;
        const body = { name: d.name, lang: d.lang, public: d.public, system: d.system, words: d.text.split(/\r?\n/) };
        try {
          if (d.id) await this.api('wordsets/' + d.id, 'PUT', body); else await this.api('wordsets', 'POST', body);
          this.deckEdit = null; this.say('Набор сохранён'); this.loadDecks();
        } catch (e) { this.say(e.message); }
      },
      async removeDeck(d) {
        if (!confirm('Удалить набор «' + d.name + '»?')) return;
        try { await this.api('wordsets/' + d.id, 'DELETE'); this.loadDecks(); } catch (e) { this.say(e.message); }
      },

      // ---------- профиль и админка ----------
      async loadProfile() { if (this.isRegistered) { try { this.profile = await this.api('me'); } catch (e) { this.say(e.message); } } },
      async loadUsers() { try { this.adminUsers = (await this.api('admin/users?q=' + encodeURIComponent(this.adminQ))).users; } catch (e) { this.say(e.message); } },
      async toggleBan(u) {
        try { await this.api('admin/users/' + u.id + '/ban', 'POST', { banned: u.is_banned != 1 }); this.loadUsers(); } catch (e) { this.say(e.message); }
      },
    },

    async mounted() {
      cfgReady = this.api('config').then(d => { this.wsPort = d.ws_port; }).catch(() => { /* порт по умолчанию */ });
      await cfgReady;
      if (this.token && !this.ws) {
        try { const d = await this.api('me'); this.user = d.user; this.connect(); } catch (e) { /* logout уже вызван при 401 */ }
      }
      // отправка штрихов пачками раз в 40 мс
      setInterval(() => { if (drawBuf.length) { this.send('draw', { ops: drawBuf }); drawBuf = []; } }, 40);
    },
  }).mount('#app');
})();
