/* 離線資料（admin_download 讀取）：依運具分頁（#/data?transport=bus），清單由 /txapi/admin_download/status?transport=all 的運具產生。
   各分頁：開放狀態與開關（admin_transport）、資料庫狀態與備份、重建與換回（admin_download_to_sqlite 寫入）、
   先檢查（sync dry_run，讀取）、指定範圍與類別同步（admin_download 寫入；自動接著呼叫，顯示進度與 next_in 倒數、可停止）、
   公車各範圍的 DataVersion 與上次檢查時間、更新紀錄、檔案清單。沒有寫入權限的按鈕不顯示。
   公車另有「資料品質摘要」（admin_download_to_sqlite/quality，讀取）：唯讀檢視，資料一律來自 TDX 自動更新，這裡不提供修正；
   有 admin_sqlite 讀取權限時，各筆可連到資料庫頁看原始列。 */
import { auth, can, api, bytes } from '../../panel/ui/index.js';

const RESULT_KEEP = 200;   // 同步結果在畫面上保留幾筆

export default {
  name: 'PageData',
  data: () => ({
    auth, st: null, err: '', loading: false, ts: null, tstErr: '',
    filter: { group: '', category: '', force: false }, skipDiff: false,
    dry: null, sync: null, results: [], running: false, stopReq: false, wait: 0,
    busy: '', msg: '', msgTone: '', problems: [], openGroups: {}, showLog: 20,
    qual: null, qualErr: '', qualLoading: false, qualOpen: {}
  }),
  style: `
.dt-tabs { display: flex; gap: 6px; flex-wrap: wrap; }
.dt-tabs a { padding: 8px 14px; border: 1px solid var(--line); border-radius: 10px; text-decoration: none; color: var(--text); font-weight: 600; }
.dt-tabs a.cur { background: var(--accent); border-color: var(--accent); color: #fff; }
.dt-acts { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 10px; }
.dt-acts .primary { background: var(--accent); color: #fff; border-color: var(--accent); }
.dt-acts .danger { color: var(--bad); border-color: var(--bad); }
.dt-acts label { display: inline-flex; gap: 6px; align-items: center; font-size: 13px; }
.dt-msg { margin-top: 10px; border-radius: 10px; padding: 8px 12px; font-size: 13px; background: var(--chip); overflow-wrap: anywhere; }
.dt-msg.ok { background: var(--ok-bg); color: var(--ok); } .dt-msg.bad { background: var(--bad-bg); color: var(--bad); } .dt-msg.warn { background: var(--warn-bg); color: var(--warn); }
.dt-msg ul { margin: 6px 0 0; padding-left: 18px; }
.dt-form { display: grid; gap: 10px; grid-template-columns: minmax(0, 1fr); }
@media (min-width: 640px) { .dt-form { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.dt-form label { display: grid; gap: 4px; font-size: 12.5px; color: var(--muted); min-width: 0; }
.dt-form select { width: 100%; min-width: 0; }
.dt-why { font-size: 12.5px; color: var(--warn); overflow-wrap: anywhere; }
.dt-tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
.dt-tbl th, .dt-tbl td { text-align: left; padding: 6px 6px; border-bottom: 1px solid var(--line); vertical-align: top; }
.dt-tbl th { color: var(--muted); font-weight: 600; white-space: nowrap; }
.dt-tbl td.n { text-align: right; font-variant-numeric: tabular-nums; }
.dt-scroll { overflow-x: auto; -webkit-overflow-scrolling: touch; }
.dt-list { margin: 8px 0 0; padding: 0; list-style: none; font-size: 12.5px; }
.dt-list li { padding: 5px 0; border-top: 1px solid var(--line); overflow-wrap: anywhere; }
.dt-list li:first-child { border-top: 0; }
.dt-list .t { color: var(--muted); }
.dt-list .bad { color: var(--bad); }
.dt-grp { border-top: 1px solid var(--line); padding: 8px 0; }
.dt-grp:first-of-type { border-top: 0; }
.dt-grp button.link { background: none; border: 0; padding: 0; min-height: 0; color: var(--accent); font-size: 14px; cursor: pointer; text-align: left; }
.dt-grp .cnt { color: var(--muted); font-size: 12.5px; margin-left: 6px; }
.dt-q-note { margin: 0 0 8px; font-size: 12.5px; color: var(--muted); }
.dt-q-tot { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
.dt-q-sub { font-size: 12px; color: var(--muted); overflow-wrap: anywhere; }
.dt-prog { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 10px; font-size: 13px; }
`,
  computed: {
    canRead() { return can('admin_download', 'read'); },
    canSync() { return can('admin_download', 'write'); },
    canBuild() { return can('admin_download_to_sqlite', 'write'); },
    canTransportRead() { return can('admin_transport', 'read'); },
    canTransport() { return can('admin_transport', 'write'); },
    canQuality() { return can('admin_download_to_sqlite', 'read'); },
    canBrowse() { return can('admin_sqlite', 'read'); },
    qualChecks() {
      const q = this.qual;
      if (!q || !q.exists) return [];
      const c = q.checks, tot = q.totals;
      return [
        { k: 'spread', title: '同站位的站牌相距超過 ' + q.spread_m + ' 公尺', total: tot.spread, items: c.spread },
        { k: 'multi_name', title: '一個站位有多個站名', total: tot.multi_name, items: c.multi_name },
        { k: 'no_en', title: '缺英文站名的站牌', total: tot.no_en, items: c.no_en },
        { k: 'no_station', title: '沒有 StationID 的站牌（各自算一個站位）', total: tot.no_station, items: c.no_station },
        { k: 'no_pos', title: '沒有座標的站牌', total: tot.no_pos, items: c.no_pos }
      ].filter(x => x.total > 0);
    },
    list() { return this.st ? Object.values(this.st.status) : []; },
    t() {
      const q = this.$route.query.transport;
      return this.list.some(x => x.transport === q) ? q : (this.list[0] && this.list[0].transport) || '';
    },
    cur() { return this.list.find(x => x.transport === this.t) || null; },
    sq() { return (this.cur && this.cur.sqlite) || {}; },
    bus() { return (this.cur && this.cur.bus) || null; },
    tst() { return this.ts ? this.ts.transports.find(x => x.transport === this.t) || null : null; },
    open() { return this.tst ? this.tst.open : this.cur && this.cur.open; },
    groups() { return this.cur ? Object.entries(this.cur.groups).map(([k, g]) => ({ k, ...g })) : []; },
    categories() {
      const seen = new Map();
      (this.cur ? this.cur.items : []).forEach(i => { if (!seen.has(i.category)) seen.set(i.category, (this.st.categories || {})[i.category] || i.category); });
      return [...seen].map(([k, label]) => ({ k, label }));
    },
    counts() { return Object.entries(this.sq.counts || {}); },
    backups() { return Object.entries(this.sq.backups || {}); },
    stale() { return Object.entries(this.sq.stale || {}); },
    query() {
      const q = { service: 'tdx', transport: this.t };
      if (this.filter.group) q.group = this.filter.group;
      if (this.filter.category) q.category = this.filter.category;
      if (this.filter.force) q.force = 1;
      return q;
    },
    itemsBy() {
      const m = {};
      (this.cur ? this.cur.items : []).forEach(i => { (m[i.group] = m[i.group] || []).push(i); });
      return m;
    }
  },
  watch: {
    'auth.checked': { immediate: true, handler(v) { if (v && this.canRead) this.load(); } },
    t() { this.dry = null; this.sync = null; this.results = []; this.msg = ''; this.problems = []; this.filter = { group: '', category: '', force: false }; this.loadQuality(); }
  },
  beforeUnmount() { this.stopReq = true; },
  methods: {
    bytes,
    num(n) { return n == null ? '—' : Number(n).toLocaleString(); },
    tab(t) { return { path: '/data', query: { transport: t } }; },
    note(text, tone = '', problems = []) { this.msg = text; this.msgTone = tone; this.problems = problems; },
    async load() {
      this.loading = true;
      try {
        this.st = await api('admin_download', 'status', undefined, { transport: 'all', log: 200 });
        this.err = '';
      } catch (e) { this.err = e.message; }
      if (this.canTransportRead) {
        try { this.ts = await api('admin_transport', 'status'); this.tstErr = ''; } catch (e) { this.tstErr = e.message; }
      }
      this.loading = false;
      this.loadQuality();
    },
    // 公車資料品質摘要（唯讀）：切到公車分頁或重新整理時取一次
    async loadQuality() {
      if (this.t !== 'bus' || !this.canQuality || this.qualLoading) return;
      this.qualLoading = true;
      try {
        this.qual = await api('admin_download_to_sqlite', 'quality', undefined, { transport: 'bus' });
        this.qualErr = '';
      } catch (e) { this.qualErr = e.message; }
      this.qualLoading = false;
    },
    qualToggle(k) { this.qualOpen = { ...this.qualOpen, [k]: !this.qualOpen[k] }; },
    scopeText(m) { return Object.entries(m || {}).map(([k, n]) => k + ' ' + n).join('、'); },
    /** 資料庫頁的連結（唯讀瀏覽 bus.sqlite），沒有 admin_sqlite 讀取權限時回 null */
    browse(t, f) { return this.canBrowse ? { path: '/sqlite', query: { db: 'bus', t, f } } : null; },
    checkLink(k, x) {
      if (k === 'spread' || k === 'multi_name') return this.browse('stop', ['scope:eq:' + x.scope, 'station_id:eq:' + x.station_id]);
      return this.browse('stop', ['stop_uid:eq:' + x.stop_uid]);
    },
    checkText(k, x) {
      if (k === 'spread') return x.scope + ' 站位 ' + x.station_id + '（' + x.stops + ' 個站牌）最遠 ' + x.max_m + ' 公尺：'
        + x.pair.map(p => p.name + ' ' + p.stop_uid).join(' ↔ ');
      if (k === 'multi_name') return x.scope + ' 站位 ' + x.station_id + '（' + x.stops + ' 個站牌）：' + x.names.map(n => n.name + '×' + n.stops).join('、');
      return x.scope + ' ' + x.stop_uid + ' ' + (x.name || '') + (x.station_id ? '（站位 ' + x.station_id + '）' : '');
    },
    async setOpen(on) {
      const title = this.cur.title;
      if (!confirm((on ? '開放' : '關閉') + title + '的公開查詢？' + (on ? '（會先跑開放前檢查）' : '（關閉後公開 API 回「服務未開放」，前端隱藏該運具）'))) return;
      this.busy = 'open';
      try {
        await api('admin_transport', on ? 'enable' : 'disable', { transport: this.t });
        this.note(title + (on ? '已開放' : '已關閉'), 'ok');
      } catch (e) {
        this.note(e.message, 'bad', (e.data && e.data.problems) || []);
      }
      this.busy = '';
      this.load();
    },
    async build() {
      if (!confirm('重建 ' + this.sq.db + '.sqlite？' + (this.skipDiff ? '（不做筆數落差檢查）' : ''))) return;
      this.busy = 'build';
      this.note('重建中⋯（公車約需 30 秒以上）');
      try {
        const q = { transport: this.t };
        if (this.skipDiff) q.skip_diff = 1;
        const d = await api('admin_download_to_sqlite', 'build', {}, q);
        const notes = (d.rebuilt && d.rebuilt.notes) || [];   // 不擋換上的提醒（例如沒有座標的站牌數）
        this.note('重建完成' + (d.hint ? '：' + d.hint : '') + (notes.length ? '（附註如下）' : ''), 'ok', notes);
      } catch (e) {
        const d = e.data || {};
        this.note(e.message + (d.hint ? '：' + d.hint : ''), 'bad', d.problems || []);
      }
      this.busy = '';
      this.load();
    },
    async rollback() {
      if (!confirm('換回 ' + this.sq.db + '.sqlite 的上一版？（來源檔有變也不會自動重建，之後要手動重建換上新版）')) return;
      this.busy = 'rollback';
      try {
        const d = await api('admin_download_to_sqlite', 'rollback', {}, { transport: this.t });
        this.note('已換回上一版：' + (d.next || ''), 'ok');
      } catch (e) { this.note(e.message, 'bad'); }
      this.busy = '';
      this.load();
    },
    async dryRun() {
      this.busy = 'dry';
      try {
        this.dry = await api('admin_download', 'sync', undefined, { ...this.query, dry_run: 1 });
        this.note('');
      } catch (e) { this.note(e.message, 'bad'); }
      this.busy = '';
    },
    async runSync() {
      this.running = true;
      this.stopReq = false;
      this.dry = null;
      this.results = [];
      const q = { ...this.query };
      if (q.force) q.since = Math.floor(Date.now() / 1000);   // force：以這次開始前的檔為舊，分批呼叫都用同一個時間
      this.note('同步中⋯（每分鐘最多 ' + (this.st.budget.per_minute) + ' 次 TDX 呼叫）');
      for (;;) {
        let d;
        try {
          d = await api('admin_download', 'sync', {}, q);
        } catch (e) {
          d = e.data && e.data.action === 'download' ? e.data : null;
          if (!d) { this.note(e.message, 'bad'); break; }
        }
        this.sync = d;
        this.results = [...(d.results || []).slice().reverse(), ...this.results].slice(0, RESULT_KEEP);
        if (d.done && d.partial) {
          this.note('篩選的項目已同步完成；這個運具還有其他項目沒同步，所以不建檔。不選群組與類別再同步一次（或按「重建」）', 'warn');
          break;
        }
        if (d.done) {
          const s = d.sqlite;
          this.note('同步完成' + (s ? (s.ok ? (s.rebuilt ? '，資料庫已重建' : '，資料庫不必重建') : '，資料庫重建失敗：' + s.error) : ''), s && !s.ok ? 'bad' : 'ok');
          break;
        }
        if (d.failed) { this.note('有 ' + d.failed + ' 個項目失敗，先停下；看下方結果後再按同步', 'bad'); break; }
        if (this.stopReq) { this.note('已停止（還有 ' + d.remaining + ' 項）'); break; }
        for (this.wait = d.next_in || 0; this.wait > 0 && !this.stopReq; this.wait--) {
          await new Promise(r => setTimeout(r, 1000));
        }
        if (this.stopReq) { this.note('已停止（還有 ' + d.remaining + ' 項）'); break; }
      }
      this.wait = 0;
      this.running = false;
      this.load();
    },
    stop() { this.stopReq = true; },
    toggle(g) { this.openGroups = { ...this.openGroups, [g]: !this.openGroups[g] }; },
    resultText(r) {
      if (!r.ok) return r.error || ('HTTP ' + r.status);
      if (r.kind === 'check') return 'DataVersion ' + (r.previous_version ?? '—') + ' → ' + r.data_version + (r.pending && r.pending.length ? '，待抓 ' + r.pending.join('、') : '，沒變');
      return (r.size != null ? bytes(r.size) + ' · ' : '') + (r.replaced === false ? '內容沒變，沿用原檔' : '已存檔')
        + (r.records != null ? ' · ' + r.records + ' 筆' : '');
    },
    logText(l) {
      const r = l.result;
      if (r == null) return '';
      if (typeof r === 'string') return r;
      return Object.entries(r).map(([k, v]) => k + ' ' + (Array.isArray(v) ? v.join('、') || '—' : v)).join('，');
    }
  },
  template: `
<div v-if="!auth.checked" class="pageloading">載入中⋯</div>
<div v-else-if="!auth.user" class="pageloading">請先登入</div>
<div v-else-if="!canRead" class="pageloading">沒有下載管理（admin_download）的讀取權限</div>
<div v-else-if="err && !st" class="pageloading">無法取得離線資料狀態：{{ err }}</div>
<div v-else-if="!st" class="pageloading">載入中⋯</div>
<div v-else class="stack">
  <div class="dt-tabs">
    <router-link v-for="x in list" :key="x.transport" :to="tab(x.transport)" :class="{ cur: x.transport === t }">{{ x.title }}</router-link>
    <button type="button" style="margin-left:auto" :disabled="loading || running" @click="load">{{ loading ? '更新中⋯' : '重新整理' }}</button>
  </div>
  <div v-if="err" class="err">{{ err }}</div>

  <template v-if="cur">
  <div class="grid">
    <Card title="對外開放">
      <template #side><span class="mono">{{ t }}</span></template>
      <KvRow k="狀態">
        <Chip v-if="cur.core" tone="ok">核心運具，一律開放</Chip>
        <Chip v-else :tone="open ? 'ok' : 'warn'">{{ open ? '已開放' : '未開放' }}</Chip>
      </KvRow>
      <template v-if="tst && !cur.core">
        <KvRow k="前端顯示">{{ tst.listed ? '會出現在 public_info/init' : '不會出現（' + (open ? '資料庫不可用' : '未開放') + '）' }}</KvRow>
        <KvRow k="上次變更">{{ tst.changed_at ? tst.changed_at + '（' + tst.changed_by + '）' : '—' }}</KvRow>
      </template>
      <p v-if="!cur.core && !canTransportRead" class="small muted">沒有 admin_transport 讀取權限，看不到開關紀錄</p>
      <p v-if="tstErr" class="small muted">{{ tstErr }}</p>
      <div v-if="!cur.core && canTransport" class="dt-acts">
        <button v-if="!open" type="button" class="primary" :disabled="!!busy" @click="setOpen(true)">{{ busy === 'open' ? '檢查中⋯' : '開放' }}</button>
        <button v-else type="button" class="danger" :disabled="!!busy" @click="setOpen(false)">關閉</button>
      </div>
    </Card>
    <Card title="下載檔案">
      <template #side>{{ cur.syncing ? '同步進行中' : '' }}</template>
      <KvRow k="已存檔">{{ num(cur.summary.downloaded) }} / {{ num(cur.summary.count) }}</KvRow>
      <KvRow k="待更新">{{ num(cur.summary.outdated) }}</KvRow>
      <KvRow k="容量">{{ bytes(cur.summary.bytes) }}</KvRow>
      <KvRow k="TDX 額度">{{ st.rate ? '本分鐘剩 ' + st.rate.remaining + '（' + st.rate.reset_in + ' 秒後重置）' : '—' }}</KvRow>
      <KvRow k="下載預算">{{ st.budget.left }} / {{ st.budget.per_minute }} 次／分{{ st.budget.next_in ? '（' + st.budget.next_in + ' 秒後）' : '' }}</KvRow>
    </Card>
  </div>

  <div v-if="msg" class="dt-msg" :class="msgTone">{{ msg }}
    <ul v-if="problems.length"><li v-for="p in problems" :key="p">{{ p }}</li></ul>
  </div>

  <Card title="資料庫">
    <template #side><span class="mono">sqlite/{{ sq.db }}.sqlite</span></template>
    <KvRow k="狀態">
      <Chip :tone="!sq.exists ? 'bad' : sq.fresh ? 'ok' : 'warn'">{{ !sq.exists ? '尚未建立' : sq.fresh ? '已是最新' : '待更新' }}</Chip>
      <Chip v-if="sq.pinned" tone="warn" style="margin-left:6px">已換回上一版</Chip>
    </KvRow>
    <KvRow k="最後建置">{{ sq.built_at || '—' }}</KvRow>
    <KvRow k="容量">{{ sq.size ? bytes(sq.size) : '—' }}</KvRow>
    <div v-for="[k, why] in stale" :key="k" class="dt-why">{{ k }}：{{ why }}</div>
    <div v-if="sq.failed" class="dt-msg bad">上次建檔失敗（{{ sq.failed.at }}）：{{ sq.failed.error }}</div>
    <div v-if="counts.length" class="dt-scroll" style="margin-top:8px">
      <table class="dt-tbl"><thead><tr><th>資料表</th><th style="text-align:right">筆數</th></tr></thead>
        <tbody><tr v-for="[k, n] in counts" :key="k"><td class="mono">{{ k }}</td><td class="n">{{ num(n) }}</td></tr></tbody></table>
    </div>
    <ul v-if="backups.length" class="dt-list" style="margin-top:10px">
      <li v-for="[k, b] in backups" :key="k"><span class="mono">{{ k }}</span>
        <span class="t"> · {{ b.exists ? (b.built_at || b.modified) + ' · ' + bytes(b.size) : '沒有' }}</span></li>
    </ul>
    <div v-if="canBuild" class="dt-acts">
      <button type="button" class="primary" :disabled="!!busy || running" @click="build">{{ busy === 'build' ? '重建中⋯' : '重建' }}</button>
      <label v-if="t === 'bus'"><input type="checkbox" v-model="skipDiff">不做筆數落差檢查（skip_diff）</label>
      <button type="button" :disabled="!!busy || running" @click="rollback">換回上一版</button>
    </div>
  </Card>

  <Card title="同步">
    <div class="dt-form">
      <label>{{ t === 'bus' ? '範圍' : '群組' }}
        <select v-model="filter.group" :disabled="running">
          <option value="">全部</option>
          <option v-for="g in groups" :key="g.k" :value="g.k">{{ g.k }} {{ g.name }}</option>
        </select></label>
      <label>類別
        <select v-model="filter.category" :disabled="running">
          <option value="">全部{{ t === 'bus' ? '（票價除外）' : '' }}</option>
          <option v-for="c in categories" :key="c.k" :value="c.k">{{ c.label }}</option>
        </select></label>
    </div>
    <div class="dt-acts">
      <label><input type="checkbox" v-model="filter.force" :disabled="running">強制重新取得（force）</label>
    </div>
    <div class="dt-acts">
      <button type="button" :disabled="!!busy || running" @click="dryRun">{{ busy === 'dry' ? '檢查中⋯' : '先檢查' }}</button>
      <button v-if="canSync && !running" type="button" class="primary" :disabled="!!busy" @click="runSync">開始同步</button>
      <button v-if="running" type="button" class="danger" @click="stop">停止</button>
    </div>
    <p v-if="t === 'bus'" class="small muted" style="margin:8px 0 0">公車先查各範圍的 DataVersion（{{ bus ? bus.version_check_seconds : '' }} 秒內查過就不再查），版本變了才重抓；票價只在類別選「票價」時處理。</p>
    <div v-if="dry" class="dt-msg">這次要做 {{ dry.count }} 項（不向 TDX 取得）
      <ul class="dt-list"><li v-for="(x, i) in dry.todo" :key="i"><span class="t">{{ x.kind === 'check' ? '查版本' : '取得' }}</span> <span class="mono">{{ x.path }}</span></li></ul>
    </div>
    <div v-if="sync" class="dt-prog">
      <Chip>本次 {{ sync.processed }} 項</Chip>
      <Chip :tone="sync.done ? 'ok' : ''">剩 {{ sync.remaining }} 項</Chip>
      <Chip v-if="sync.failed" tone="bad">失敗 {{ sync.failed }}</Chip>
      <span v-if="sync.stopped" class="muted">{{ sync.stopped }}</span>
      <span v-if="running && wait">{{ wait }} 秒後繼續</span>
      <span v-else-if="running">處理中⋯</span>
    </div>
    <ul v-if="results.length" class="dt-list" style="margin-top:8px">
      <li v-for="(r, i) in results" :key="i">
        <span :class="r.ok ? 't' : 'bad'">{{ r.ok ? '✓' : '✗' }} {{ r.secs }}s</span>
        <span class="mono"> {{ r.path }}</span> <span :class="r.ok ? 't' : 'bad'">· {{ resultText(r) }}</span>
      </li>
    </ul>
  </Card>

  <Card v-if="bus" title="各範圍的資料版本">
    <template #side>清單檔更新 {{ bus.manifest_updated_at || '—' }}</template>
    <div class="dt-scroll">
      <table class="dt-tbl">
        <thead><tr><th>範圍</th><th>DataVersion</th><th>待抓</th><th>上次檢查</th></tr></thead>
        <tbody><tr v-for="s in bus.scopes" :key="s.scope">
          <td><span class="mono">{{ s.scope }}</span> {{ s.name }}</td>
          <td class="n">{{ s.data_version ?? '—' }}</td>
          <td>{{ s.pending.length ? s.pending.join('、') + '（' + s.pending_version + '）' : '—' }}</td>
          <td>{{ s.checked_at || '—' }}<span v-if="s.check_due" class="muted">（該查了）</span></td>
        </tr></tbody>
      </table>
    </div>
  </Card>

  <Card v-if="t === 'bus' && canQuality" title="資料品質摘要">
    <template #side>唯讀{{ qual && qual.built_at ? ' · 資料庫 ' + qual.built_at : '' }}</template>
    <p class="dt-q-note">資料一律來自 TDX 自動更新，這裡只統計現用的 bus.sqlite 供檢視，不在這裡修正；下次同步、重建時依新資料重算。</p>
    <div v-if="qualErr" class="dt-msg bad">{{ qualErr }}</div>
    <div v-else-if="!qual" class="empty">{{ qualLoading ? '統計中⋯' : '—' }}</div>
    <div v-else-if="!qual.exists" class="empty">資料庫尚未建立</div>
    <template v-else>
      <div class="dt-q-tot">
        <Chip>站牌 {{ num(qual.totals.stops) }}</Chip>
        <Chip>站位 {{ num(qual.totals.stations) }}</Chip>
        <Chip :tone="qual.totals.flags ? 'warn' : 'ok'">品質旗標 {{ num(qual.totals.flags) }}</Chip>
      </div>
      <div class="dt-scroll">
        <table class="dt-tbl">
          <thead><tr><th>範圍</th><th style="text-align:right">站牌</th><th style="text-align:right">站位</th><th style="text-align:right">旗標</th>
            <th style="text-align:right">相距過遠</th><th style="text-align:right">多站名</th><th style="text-align:right">缺英文名</th>
            <th style="text-align:right">沒有 StationID</th><th v-if="qual.totals.no_pos" style="text-align:right">沒有座標</th></tr></thead>
          <tbody><tr v-for="s in qual.scopes" :key="s.scope">
            <td><span class="mono">{{ s.scope }}</span> {{ s.name }}</td>
            <td class="n">{{ num(s.stops) }}</td><td class="n">{{ num(s.stations) }}</td><td class="n">{{ s.flags || '' }}</td>
            <td class="n">{{ s.spread || '' }}</td><td class="n">{{ s.multi_name || '' }}</td><td class="n">{{ s.no_en || '' }}</td>
            <td class="n">{{ s.no_station || '' }}</td><td v-if="qual.totals.no_pos" class="n">{{ s.no_pos || '' }}</td>
          </tr></tbody>
        </table>
      </div>
      <h3 class="small" style="margin:12px 0 0">品質旗標（建檔時記下）</h3>
      <div v-if="!qual.flags.length" class="empty">沒有旗標</div>
      <div v-for="f in qual.flags" :key="f.flag" class="dt-grp">
        <button type="button" class="link" @click="qualToggle('f:' + f.flag)">{{ qualOpen['f:' + f.flag] ? '▾' : '▸' }} {{ f.title }}</button>
        <span class="cnt"><span class="mono">{{ f.flag }}</span> · {{ num(f.total) }}</span>
        <div class="dt-q-sub">{{ f.desc }}{{ f.desc ? '｜' : '' }}{{ scopeText(f.scopes) }}</div>
        <ul v-if="qualOpen['f:' + f.flag]" class="dt-list">
          <li v-for="(x, i) in f.items" :key="i"><span class="mono">{{ x.scope }} {{ x.target }}</span><span v-if="x.detail" class="t"> · {{ x.detail }}</span></li>
          <li v-if="f.total > f.items.length" class="t">只列前 {{ f.items.length }} 筆{{ canBrowse ? '，其餘看' : '' }}
            <router-link v-if="canBrowse" :to="browse('quality', ['flag:eq:' + f.flag])">資料庫頁</router-link></li>
        </ul>
      </div>
      <h3 class="small" style="margin:12px 0 0">站牌資料檢查（由站牌表即時統計）</h3>
      <div v-if="!qualChecks.length" class="empty">沒有發現</div>
      <div v-for="c in qualChecks" :key="c.k" class="dt-grp">
        <button type="button" class="link" @click="qualToggle('c:' + c.k)">{{ qualOpen['c:' + c.k] ? '▾' : '▸' }} {{ c.title }}</button>
        <span class="cnt">{{ num(c.total) }}</span>
        <ul v-if="qualOpen['c:' + c.k]" class="dt-list">
          <li v-for="(x, i) in c.items" :key="i">
            <router-link v-if="checkLink(c.k, x)" :to="checkLink(c.k, x)">{{ checkText(c.k, x) }}</router-link>
            <span v-else>{{ checkText(c.k, x) }}</span>
          </li>
          <li v-if="c.total > c.items.length" class="t">只列前 {{ c.items.length }} 筆</li>
        </ul>
      </div>
    </template>
  </Card>

  <Card v-if="bus" title="更新紀錄">
    <template #side>共 {{ bus.log_total }} 筆，新的在前</template>
    <div v-if="!bus.log.length" class="empty">還沒有紀錄</div>
    <ul v-else class="dt-list">
      <li v-for="(l, i) in bus.log.slice(0, showLog)" :key="i">
        <span class="t">{{ l.at }} · {{ l.kind }} · {{ l.scope }} ·</span>
        <span :class="l.status === 200 || l.status === 304 ? '' : 'bad'"> {{ l.status }}</span>
        <span class="t"> · {{ l.secs }}s</span>
        <div class="mono" style="font-size:12px">{{ l.url }}</div>
        <div class="t">{{ logText(l) }}</div>
      </li>
    </ul>
    <div v-if="bus.log.length > showLog" class="dt-acts"><button type="button" @click="showLog += 50">再多 50 筆</button></div>
  </Card>

  <Card title="檔案">
    <template #side>{{ groups.length }} 組</template>
    <div v-for="g in groups" :key="g.k" class="dt-grp">
      <button type="button" class="link" @click="toggle(g.k)">{{ openGroups[g.k] ? '▾' : '▸' }} {{ g.k }} {{ g.name }}</button>
      <span class="cnt">{{ g.downloaded }} / {{ g.count }} · {{ bytes(g.bytes) }}</span>
      <ul v-if="openGroups[g.k]" class="dt-list">
        <li v-for="i in itemsBy[g.k]" :key="i.path">
          <span class="mono">{{ i.path }}</span>
          <span class="t"> · {{ i.downloaded ? i.saved_at + ' · ' + bytes(i.size) : '尚未下載' }}</span>
          <Chip v-if="i.outdated" tone="warn" style="margin-left:6px">待更新</Chip>
        </li>
      </ul>
    </div>
  </Card>
  </template>
</div>`
};
