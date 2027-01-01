<?php
/**
 * 例假日：後臺「例假日」頁設定的年度節日（日期＋中英文名稱），查詢指定日期時決定當天用哪一種時刻表。
 *
 * 日子有 8 種：星期 0～6，加上例假日（HOLIDAY_WEEK＝7）。例假日用哪些班次在建資料庫時就標好（weekmask 的 bit 7，finderDbWeekmask；
 * 公車看 service.holidays，appBusServiceOn）：時刻表自己有寫國定假日（NationalHolidays）的照它，沒寫的用星期日的班次。
 *
 * 程式裡星期的加減（前一天、隔天）照舊只用 0～6，真正去篩班次時才經 holidayDayType() 換成日子的種類；
 * 要先用 holidayBase() 說這次查的是哪一天。只給星期、沒給日期的查詢（研究模式、一般時刻表）不看例假日。
 */

/** 例假日的「星期」：weekmask 的第 7 位元、班次代碼的 -w7 */
const HOLIDAY_WEEK = 7;

/** public_info/init 帶給前端的天數（前端的日期只能選今天起七天，多帶一些給開著沒重新整理的頁面） */
const HOLIDAY_INIT_DAYS = 30;

/** 例假日設定檔（不進版控，由後臺「例假日」頁寫入）：{"2027-01-01": {"zh": "元旦", "en": "New Year's Day", "at": "…", "by": "…"}, …} */
function holidayFile()
{
    return APP_CUSTOM_LIBS . '/txapi/holidays.json';
}

/** 全部的例假日（日期 => 名稱，依日期排序）；一次請求讀一次檔。$use：true＝重讀，陣列＝改用這一份（測試用，不寫檔） */
function holidayAll($use = false)
{
    static $all = null;
    if ($all === null || $use !== false) {
        $j = is_array($use) ? $use : (is_file(holidayFile()) ? json_decode((string) @file_get_contents(holidayFile()), true) : null);
        $all = is_array($j) ? $j : [];
        ksort($all);
    }
    return $all;
}

/** 這一天（YYYY-MM-DD）是哪一個例假日：['date', 'name' => ['Zh_tw', 'En']]；不是回 null */
function holidayOn($date)
{
    $h = $date === null ? null : (holidayAll()[$date] ?? null);
    return $h === null ? null : ['date' => $date, 'name' => ['Zh_tw' => (string) ($h['zh'] ?? ''), 'En' => (string) ($h['en'] ?? '')]];
}

/** 今天前一天起 HOLIDAY_INIT_DAYS 天內的例假日（給前端標日期用） */
function holidaySoon()
{
    $d = new DateTimeImmutable('yesterday', new DateTimeZone('Asia/Taipei'));
    $from = $d->format('Y-m-d');
    $to = $d->modify('+' . HOLIDAY_INIT_DAYS . ' days')->format('Y-m-d');
    return array_values(array_filter(array_map('holidayOn', array_keys(holidayAll())), function ($h) use ($from, $to) { return $h['date'] >= $from && $h['date'] <= $to; }));
}

/** 這次查的是哪一天（YYYY-MM-DD；null＝只給星期，不看例假日）。不帶參數只讀目前的值 */
function holidayBase(...$date)
{
    static $base = null;
    if ($date) {
        $base = $date[0];
    }
    return $base;
}

/** 星期（0～6）→ 日子的種類：離查詢日最近的那個星期幾（前後三天內）是例假日時回 HOLIDAY_WEEK，否則原樣（已經是 7 的也原樣） */
function holidayDayType($week)
{
    static $memo = [], $from = null, $of = null;   // 一次查詢會問上萬次：同一個查詢日、同一份設定只算一次
    $week = (int) $week;
    $base = holidayBase();
    if ($base === null || $week === HOLIDAY_WEEK || !($all = holidayAll())) {
        return $week;
    }
    if ($base !== $from || $all !== $of) {
        list($memo, $from, $of) = [[], $base, $all];
    }
    if (!isset($memo[$week])) {
        $d = new DateTimeImmutable($base);
        $n = (($week - (int) $d->format('w')) % 7 + 10) % 7 - 3;
        $memo[$week] = holidayOn($d->modify(($n < 0 ? '' : '+') . $n . ' days')->format('Y-m-d')) ? HOLIDAY_WEEK : $week;
    }
    return $memo[$week];
}

/** 讀、改、寫例假日設定（全程持鎖）：$edit 收到全部、回傳改好的全部；寫不進去丟例外 */
function holidaySave(callable $edit)
{
    $file = holidayFile();
    return rebuildLock($file . '.lock', INF, function () use ($file, $edit) {
        $all = $edit(holidayAll(true));
        ksort($all);
        $json = json_encode((object) $all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if (!rebuildWrite($file, $json)) {
            throw new RuntimeException('cannot write custom/libs/txapi/holidays.json');
        }
        return holidayAll(true);
    })[1];
}
