<?php
/**
 * 例假日（路由權限 admin_holiday；例假日用哪一種時刻表見 txapi/holiday.php）：
 *   GET  /txapi/admin_holiday/list     全部的例假日（依日期）與快選名稱（讀取權限）
 *   POST /txapi/admin_holiday/save     新增或修改一天：date（YYYY-MM-DD）、zh、en；改日期時另帶 old_date（原本的日期）（寫入權限）
 *   POST /txapi/admin_holiday/delete   刪除一天：date（寫入權限）
 * 後臺頁面用登入的 cookie，AI 代理和腳本帶 PAT，都是同一組（代理的操作說明在 agent/skills/holiday/SKILL.md）。
 * 一天只有一個名稱。存 custom/libs/txapi/holidays.json，存好後下一次查詢就生效，不用重建資料庫。
 */

const ADMIN_HOLIDAY_NAME_MAX = 60;   // 中英文名稱各最多幾個字

function actionAdminHoliday()
{
    header('Cache-Control: no-store');
    $funcs = ['list', 'save', 'delete'];
    $func = adminFunc() ?: 'list';
    if (!in_array($func, $funcs, true)) {
        adminUnknownFunc('admin_holiday', $funcs);
    }
    $base = ['action' => 'admin_holiday', 'func' => $func];
    if ($func === 'list') {
        adminRequire('admin_holiday', 'read');
        sendJson(200, ['ok' => true] + $base + adminHolidayList());
    }
    $u = adminRequire('admin_holiday', 'write');
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        appError(40501);   // 帶 PAT 的也一樣：只開網址不能改到資料
    }
    $fail = function ($status, $message) use ($base) {
        sendJson($status, ['ok' => false] + $base + ['error' => $message, 'message' => $message]);
    };
    $date = adminHolidayDate('date');
    if ($date === null) {
        $fail(400, '日期要是存在的日期，格式 YYYY-MM-DD');
    }
    if ($func === 'delete') {
        if (!isset(holidayAll()[$date])) {
            $fail(404, $date . ' 不在例假日裡');
        }
        $edit = function (array $all) use ($date) { return array_diff_key($all, [$date => 1]); };
    } else {
        $name = [];
        foreach (['zh' => '中文名稱', 'en' => '英文名稱'] as $k => $label) {
            $v = adminParam($k);
            $name[$k] = is_string($v) ? trim(preg_replace('/\s+/u', ' ', $v) ?? '') : '';
            if ($name[$k] === '' || mb_strlen($name[$k]) > ADMIN_HOLIDAY_NAME_MAX) {
                $fail(400, $label . '要填，最多 ' . ADMIN_HOLIDAY_NAME_MAX . ' 個字');
            }
        }
        $old = (string) adminParam('old_date') === '' ? null : adminHolidayDate('old_date');
        if ((string) adminParam('old_date') !== '' && !isset(holidayAll()[(string) $old])) {
            $fail(404, '要修改的那一天（old_date）不在例假日裡');
        }
        if ($date !== $old && isset(holidayAll()[$date])) {
            $fail(409, $date . ' 已經是「' . holidayAll()[$date]['zh'] . '」，一天只能有一個');
        }
        $edit = function (array $all) use ($date, $old, $name, $u) {
            return [$date => $name + ['at' => downloadFmtTime(time()), 'by' => $u['username']]] + array_diff_key($all, [(string) $old => 1]);
        };
    }
    try {
        holidaySave($edit);
    } catch (Throwable $e) {
        $fail(500, $e->getMessage());
    }
    sendJson(200, ['ok' => true] + $base + adminHolidayList());
}

/** 日期參數；不是存在的日期回 null */
function adminHolidayDate($param)
{
    $v = adminParam($param);
    $d = is_string($v) ? DateTime::createFromFormat('!Y-m-d', $v) : false;
    return $d && $d->format('Y-m-d') === $v ? $v : null;
}

/** 全部的例假日與快選名稱 */
function adminHolidayList()
{
    $rows = [];
    foreach (holidayAll() as $date => $h) {
        $rows[] = ['date' => $date] + $h;
    }
    return ['holidays' => $rows, 'names' => json_decode((string) file_get_contents(__DIR__ . '/../data/holiday_names.json'), true)['Names'] ?? []];
}
