/* 例假日（admin_holiday）：年度節日的日期與中英文名稱。查詢指定日期時，例假日用例假日的班次（規則見 libs/txapi/holiday.php） */
import { auth, can, api } from '../../panel/ui/index.js';

const WD = ['日', '一', '二', '三', '四', '五', '六'];
const blank = () => ({ old: '', date: '', zh: '', en: '' });

export default {
  name: 'PageHolidays',
  data: () => ({
    auth, rows: null, names: [], year: String(new Date().getFullYear()), f: blank(), err: '', msg: '', busy: false
  }),
  style: `
.hol .ok { background: var(--ok-bg); color: var(--ok); border-radius: 12px; padding: 10px 14px; }
.hol .chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
.hol .chips button, .hol .years button, .hol .row button { min-height: 34px; padding: 4px 10px; font-size: 13px; }
.hol .chips button.cur, .hol .years button.cur { background: var(--accent); color: #fff; border-color: var(--accent); }
.hol form { display: grid; gap: 10px; grid-template-columns: 1fr; }
@media (min-width: 640px) { .hol form { grid-template-columns: 170px 1fr 1fr auto; align-items: end; } }
.hol label { display: grid; gap: 4px; font-size: 13px; color: var(--muted); min-width: 0; }
.hol input { width: 100%; min-width: 0; }
.hol button.primary { background: var(--accent); color: #fff; border-color: var(--accent); font-weight: 600; }
.hol button.danger { color: var(--bad); }
.hol .btns { display: flex; gap: 6px; }
.hol .years { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 6px; }
.hol .row { display: grid; grid-template-columns: 116px 1fr auto; gap: 10px; align-items: center; border-top: 1px solid var(--line); padding: 10px 0; }
.hol .row.cur { background: var(--ok-bg); }
.hol .row time { font-variant-numeric: tabular-nums; }
.hol .row time.sun { color: var(--bad); }
.hol .row b, .hol .row small { display: block; overflow-wrap: anywhere; }
.hol .row small { color: var(--muted); }
.hol .past { opacity: .55; }
`,
  computed: {
    canRead() { return can('admin_holiday', 'read'); },
    canWrite() { return can('admin_holiday', 'write'); },
    years() {
      const y = new Date().getFullYear();
      return [...new Set([String(y), String(y + 1), this.year, ...(this.rows || []).map(r => r.date.slice(0, 4))])].sort();
    },
    list() { return (this.rows || []).filter(r => r.date.startsWith(this.year)); },
    today() { return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Taipei' }).format(new Date()); }
  },
  watch: { 'auth.checked': { immediate: true, handler(v) { if (v && this.canRead) this.call('list'); } } },
  methods: {
    count(y) { return (this.rows || []).filter(r => r.date.startsWith(y)).length; },
    wd(date) { return new Date(date + 'T00:00:00Z').getUTCDay(); },
    text(date) { return Number(date.slice(5, 7)) + '/' + Number(date.slice(8)) + '（' + WD[this.wd(date)] + '）'; },
    async call(func, body, done) {
      this.busy = true; this.err = '';
      try {
        const d = await api('admin_holiday', func, body);
        this.rows = d.holidays; this.names = d.names;
        this.msg = done || '';
        return true;
      } catch (e) { this.err = e.message; this.msg = ''; return false; } finally { this.busy = false; }
    },
    /* 快選：填中英文名稱；每年固定同一天的連日期一起填（用下面選的年份） */
    pick(n) {
      this.f.zh = n.zh; this.f.en = n.en;
      if (!this.f.old) this.f.date = n.day ? this.year + '-' + n.day : '';
    },
    async save() {
      const f = this.f;
      if (!await this.call('save', { date: f.date, zh: f.zh, en: f.en, old_date: f.old }, (f.old ? '已修改 ' : '已新增 ') + f.date + ' ' + f.zh)) return;
      this.year = f.date.slice(0, 4);
      // 連放好幾天的（春節）名稱一樣：留著名稱，只清日期
      this.f = f.old ? blank() : { ...f, date: '' };
    },
    edit(r) { this.f = { old: r.date, date: r.date, zh: r.zh, en: r.en }; window.scrollTo({ top: 0, behavior: 'smooth' }); },
    async del(r) {
      if (!confirm('刪除 ' + r.date + ' ' + r.zh + '？')) return;
      if (await this.call('delete', { date: r.date }, '已刪除 ' + r.date + ' ' + r.zh) && this.f.old === r.date) this.f = blank();
    }
  },
  template: `
<div>
  <div v-if="!auth.checked" class="pageloading">載入中⋯</div>
  <div v-else-if="!auth.user" class="pageloading">請先登入</div>
  <div v-else-if="!canRead" class="pageloading">沒有例假日（admin_holiday）的讀取權限</div>
  <div v-else class="stack hol">
    <div v-if="err" class="err">{{ err }}</div>
    <div v-if="msg" class="ok" role="status">{{ msg }}</div>
    <Card v-if="canWrite" :title="f.old ? '修改 ' + f.old : '新增例假日'">
      <div class="chips" aria-label="快選節日名稱">
        <button v-for="n in names" :key="n.zh" type="button" :class="{ cur: f.zh === n.zh }" @click="pick(n)">{{ n.zh }}</button>
      </div>
      <form @submit.prevent="save">
        <label>日期<input v-model="f.date" type="date" required></label>
        <label>中文名稱<input v-model.trim="f.zh" required maxlength="60"></label>
        <label>英文名稱<input v-model.trim="f.en" required maxlength="60" lang="en"></label>
        <div class="btns"><button type="submit" class="primary" :disabled="busy">{{ f.old ? '儲存' : '新增' }}</button>
          <button v-if="f.old" type="button" @click="f = { old: '', date: '', zh: '', en: '' }">取消</button></div>
      </form>
      <p class="small muted" style="margin:10px 0 0">連續放假的每一天各加一筆，補假也要加。存好後下一次查詢就生效，不用重建資料庫。</p>
    </Card>
    <Card v-if="rows" title="例假日">
      <div class="years"><button v-for="y in years" :key="y" type="button" :class="{ cur: y === year }" @click="year = y">{{ y }}（{{ count(y) }}）</button></div>
      <div v-if="!list.length" class="empty">{{ year }} 年還沒有設定，這一年一律照星期幾查</div>
      <div v-for="r in list" :key="r.date" class="row" :class="{ cur: r.date === f.old, past: r.date < today }">
        <time :datetime="r.date" :class="{ sun: wd(r.date) === 0 }">{{ text(r.date) }}</time>
        <div><b>{{ r.zh }}</b><small>{{ r.en }}</small></div>
        <div v-if="canWrite" class="btns"><button type="button" :disabled="busy" @click="edit(r)">修改</button><button type="button" class="danger" :disabled="busy" @click="del(r)">刪除</button></div>
      </div>
    </Card>
    <Card title="查詢時怎麼用">
      <p class="small" style="margin:0">選到例假日時，時刻表自己有寫國定假日班次的照它（捷運、臺南公車），沒寫的用星期日的班次（臺鐵、高鐵、其他公車）。公車指定日期停駛、加開的仍然優先。只選星期幾的查詢（研究模式）不看例假日。</p>
    </Card>
  </div>
</div>`
};
