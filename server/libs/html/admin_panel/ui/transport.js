/* 運具切換（查詢功能、查詢測試共用）：分頁清單來自 /txapi/admin_auth/me 的 transports（已提供的運具，對照表的順序），
   目前的運具在網址 ?transport=…（沒帶＝第一個，鐵路）。公車的查詢功能與測試在這裡：
   BusFinder  列出 public_bus_* 的 func（各 action 不帶 func 時回的清單）與公車資料庫狀態
   BusTry     選 action 與 func、參數自由輸入（key=value 一行一個），看請求網址、回應時間與 JSON */
import { auth, can, api, txapiUrl, bytes } from '../../panel/ui/index.js';

export const BUS_ACTIONS = ['public_bus_route', 'public_bus_stop', 'public_bus_fare', 'public_bus_od'];

/** 目前的運具（網址 ?transport=，不在清單裡就用第一個） */
export function currentTransport(route) {
  const list = auth.transports || [];
  const q = route.query.transport;
  return list.some(x => x.transport === q) ? q : (list[0] && list[0].transport) || 'rail';
}

export const TransportTabs = {
  name: 'TransportTabs',
  props: { path: String },
  data: () => ({ auth }),
  style: `
.tp-tabs { display: flex; gap: 6px; flex-wrap: wrap; }
.tp-tabs a { padding: 8px 14px; border: 1px solid var(--line); border-radius: 10px; text-decoration: none; color: var(--text); font-weight: 600; }
.tp-tabs a.cur { background: var(--accent); border-color: var(--accent); color: #fff; }
`,
  computed: { cur() { return currentTransport(this.$route); } },
  template: `
<nav v-if="auth.transports.length > 1" class="tp-tabs" aria-label="運具">
  <router-link v-for="x in auth.transports" :key="x.transport" :to="{ path, query: { transport: x.transport } }"
               :class="{ cur: x.transport === cur }">{{ x.title }}</router-link>
</nav>`
};

/** 各 action 的 func 清單（GET /txapi/<action>：後臺身分在公車未開放時也可查） */
async function loadBusFuncs() {
  const out = [];
  for (const a of BUS_ACTIONS) {
    const r = await fetch(txapiUrl(a), { credentials: 'same-origin', cache: 'no-store' });
    const d = await r.json();
    if (!d.ok) throw new Error((d.errorMsg || d.error || 'HTTP ' + r.status) + '（' + a + '）');
    (d.data.funcs || []).forEach(f => out.push({ action: a, ...f }));
  }
  return out;
}

export const BusFinder = {
  name: 'BusFinder',
  data: () => ({ funcs: null, err: '', sq: null, sqErr: '' }),
  style: `
.bf + .bf { border-top: 1px solid var(--line); padding-top: 12px; margin-top: 12px; }
.bf h3 { font-size: 15px; margin: 0; overflow-wrap: anywhere; }
.bf p { margin: 6px 0; font-size: 14px; }
.bf .row { display: flex; flex-wrap: wrap; gap: 6px; font-size: 13px; }
.bf .ex { display: block; margin-top: 6px; font-size: 12.5px; overflow-wrap: anywhere; }
.bf .acts { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 6px; font-size: 13px; }
`,
  computed: { canDb() { return can('admin_download_to_sqlite', 'read'); } },
  created() { this.load(); },
  methods: {
    bytes,
    async load() {
      try { this.funcs = await loadBusFuncs(); } catch (e) { this.err = e.message; }
      if (this.canDb) {
        try { this.sq = (await api('admin_download_to_sqlite', 'status', undefined, { transport: 'bus' })).status; } catch (e) { this.sqErr = e.message; }
      }
    },
    params(f) { return Object.entries(f.params || {}); },
    tryLink(f) {
      const q = { transport: 'bus', action: f.action, func: f.func };
      const i = f.example.indexOf('?');
      if (i >= 0) q.q = f.example.slice(i + 1);
      return { path: '/try', query: q };
    }
  },
  template: `
<div class="stack">
  <Card title="公車資料庫">
    <template #side><a href="#/data?transport=bus">離線資料頁</a></template>
    <template v-if="sq">
      <KvRow k="狀態"><Chip :tone="!sq.exists ? 'bad' : sq.fresh ? 'ok' : 'warn'">{{ !sq.exists ? '尚未建立' : sq.fresh ? '已是最新' : '待更新（查詢時會先重建）' }}</Chip></KvRow>
      <KvRow k="最後建置">{{ sq.built_at || '—' }}</KvRow>
      <KvRow k="容量">{{ sq.size ? bytes(sq.size) : '—' }}</KvRow>
    </template>
    <p v-else-if="!canDb" class="small muted">沒有資料庫重建（admin_download_to_sqlite）的讀取權限，狀態請看離線資料頁</p>
    <p v-else-if="sqErr" class="err">{{ sqErr }}</p>
    <p class="small muted" style="margin:8px 0 0">公車還沒對外開放時，後臺身分照常可以呼叫 public_bus_*（回應不快取）；開放與關閉在離線資料頁。</p>
  </Card>
  <Card title="可用功能">
    <template #side>{{ funcs ? funcs.length + ' 個' : '' }}</template>
    <div v-if="err" class="err">{{ err }}</div>
    <div v-else-if="!funcs" class="empty">載入中⋯</div>
    <div v-for="f in funcs || []" :key="f.action + f.func" class="bf">
      <h3 class="mono">/txapi/{{ f.action }}/{{ f.func }}</h3>
      <p>{{ f.desc }}</p>
      <div v-if="params(f).length" class="row"><Chip v-for="[k, v] in params(f)" :key="k"><span class="mono">{{ k }}</span>：{{ v }}</Chip></div>
      <div class="acts"><router-link :to="tryLink(f)">在查詢測試開啟</router-link></div>
      <a class="ex mono" :href="f.example" target="_blank" rel="noopener">{{ f.example }}</a>
    </div>
  </Card>
</div>`
};

const parseLines = (text) => {
  const p = new URLSearchParams();
  String(text || '').split(/\n|&/).map(s => s.trim()).filter(Boolean).forEach(line => {
    const i = line.indexOf('=');
    if (i > 0) p.append(line.slice(0, i).trim(), line.slice(i + 1).trim());
  });
  return p;
};
const toLines = (qs) => [...new URLSearchParams(qs || '').entries()].map(([k, v]) => k + '=' + v).join('\n');

export const BusTry = {
  name: 'BusTry',
  data: () => ({ funcs: null, err: '', action: BUS_ACTIONS[0], func: '', text: '', res: null, status: 0, ms: 0, url: '',
                 loading: false, copied: false, size: 0 }),
  style: `
.bt-form { display: grid; gap: 10px; grid-template-columns: minmax(0, 1fr); }
@media (min-width: 640px) { .bt-form { grid-template-columns: repeat(2, minmax(0, 1fr)); } .bt-form .wide { grid-column: 1 / -1; } }
.bt-form label { display: grid; gap: 4px; font-size: 12.5px; color: var(--muted); min-width: 0; }
.bt-form select, .bt-form textarea { width: 100%; min-width: 0; box-sizing: border-box; }
.bt-form textarea { min-height: 96px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px; }
.bt-hint { font-size: 12px; color: var(--muted); overflow-wrap: anywhere; }
.bt-acts { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
.bt-acts .primary { background: var(--accent); color: #fff; border-color: var(--accent); min-width: 96px; }
.bt-url { display: flex; gap: 8px; align-items: flex-start; font-size: 12.5px; background: var(--chip); border-radius: 10px; padding: 8px 10px; }
.bt-url a { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.bt-url button { flex: 0 0 auto; font-size: 12px; padding: 2px 8px; min-height: 0; }
.bt-meta { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 8px; font-size: 13px; }
.bt-json { margin: 10px 0 0; padding: 10px; background: var(--chip); border-radius: 10px; font-size: 12px; line-height: 1.45;
  max-height: 70vh; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; }
`,
  computed: {
    actionFuncs() { return (this.funcs || []).filter(f => f.action === this.action); },
    def() { return this.actionFuncs.find(f => f.func === this.func) || null; },
    params() { return this.def ? Object.entries(this.def.params || {}) : []; },
    pretty() { return this.res === null ? '' : JSON.stringify(this.res, null, 2); }
  },
  watch: { '$route.query': { handler() { this.sync(); }, deep: true } },
  async created() {
    try { this.funcs = await loadBusFuncs(); } catch (e) { this.err = e.message; }
    this.sync();
  },
  methods: {
    bytes,
    /* 網址 → 表單：?transport=bus&action=…&func=…&q=<查詢字串>；有 q 就執行 */
    sync() {
      if (!this.funcs) return;
      const q = this.$route.query;
      this.action = BUS_ACTIONS.includes(q.action) ? q.action : BUS_ACTIONS[0];
      const fs = this.actionFuncs;
      this.func = fs.some(f => f.func === q.func) ? q.func : (fs[0] && fs[0].func) || '';
      this.text = toLines(q.q || '');
      if (typeof q.q === 'string') this.run(); else { this.res = null; this.url = ''; }
    },
    push(withQuery) {
      const query = { transport: 'bus', action: this.action, func: this.func };
      if (withQuery) query.q = parseLines(this.text).toString();
      const same = JSON.stringify(query) === JSON.stringify(this.$route.query);
      if (same && withQuery) this.run(); else this.$router.push({ path: '/try', query });
    },
    setAction() { this.func = (this.actionFuncs[0] && this.actionFuncs[0].func) || ''; this.push(false); },
    example() {
      const ex = this.def && this.def.example;
      const i = ex ? ex.indexOf('?') : -1;
      this.text = i >= 0 ? toLines(ex.slice(i + 1)) : '';
    },
    async run() {
      this.loading = true;
      this.url = txapiUrl(this.action, this.func, parseLines(this.text));
      const t0 = performance.now();
      try {
        const r = await fetch(this.url, { cache: 'no-store', credentials: 'same-origin' });
        const body = await r.text();
        this.ms = Math.round(performance.now() - t0);
        this.status = r.status;
        this.size = body.length;
        try { this.res = JSON.parse(body); } catch (e) { this.res = body; }
      } catch (e) {
        this.status = 0;
        this.res = { error: e.message };
      }
      this.loading = false;
    },
    async copy() {
      try { await navigator.clipboard.writeText(location.origin + this.url); this.copied = true; setTimeout(() => { this.copied = false; }, 1500); } catch (e) { /* 不支援就算了 */ }
    }
  },
  template: `
<div class="stack">
  <Card title="公車 API 測試">
    <div v-if="err" class="err">{{ err }}</div>
    <div v-else-if="!funcs" class="empty">載入中⋯</div>
    <template v-else>
      <div class="bt-form">
        <label>action
          <select v-model="action" @change="setAction"><option v-for="a in BUS_ACTIONS" :key="a" :value="a">{{ a }}</option></select></label>
        <label>func
          <select v-model="func" @change="push(false)"><option v-for="f in actionFuncs" :key="f.func" :value="f.func">{{ f.func }}</option></select></label>
        <div v-if="def" class="wide bt-hint">{{ def.desc }}</div>
        <label class="wide">參數（key=value，一行一個）
          <textarea v-model="text" spellcheck="false" autocapitalize="off"></textarea></label>
        <div v-if="params.length" class="wide bt-hint">
          <div v-for="[k, v] in params" :key="k"><span class="mono">{{ k }}</span>：{{ v }}</div>
        </div>
      </div>
      <div class="bt-acts">
        <button type="button" class="primary" :disabled="loading || !func" @click="push(true)">{{ loading ? '查詢中⋯' : '送出' }}</button>
        <button type="button" :disabled="!def || !def.example" @click="example">填入範例</button>
      </div>
    </template>
  </Card>
  <Card v-if="url" title="結果">
    <div class="bt-url"><a class="mono" :href="url" target="_blank" rel="noopener">{{ url }}</a>
      <button type="button" @click="copy">{{ copied ? '已複製' : '複製' }}</button></div>
    <div class="bt-meta">
      <Chip :tone="status >= 200 && status < 300 ? 'ok' : 'bad'">HTTP {{ status || '—' }}</Chip>
      <Chip>{{ ms }} ms</Chip><Chip>{{ bytes(size) }}</Chip>
    </div>
    <pre class="bt-json mono">{{ pretty }}</pre>
  </Card>
</div>`,
  setup() { return { BUS_ACTIONS }; }
};
