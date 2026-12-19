<?php
/**
 * 運具開放與關閉（路由權限 admin_transport；規格第 12.3 節）：
 *   GET  /txapi/admin_transport/status               各運具的開放狀態、資料庫是否可用、開關紀錄（讀取權限）
 *   POST /txapi/admin_transport/enable?transport=…   開放：先跑開放前檢查（TRANSPORT_DB_FUNCS 的 open_check），沒通過回 409 與原因（寫入權限）
 *   POST /txapi/admin_transport/disable?transport=…  關閉：該運具的公開查詢回 50321，後臺照常可用（寫入權限）
 * 核心運具（core，目前是鐵路）一律開放，不能關閉（回 409）。狀態存 custom/libs/txapi/transports.json（見 transport.php）。
 */

const ADMIN_TRANSPORT_HISTORY_SHOW = 20;   // status 回傳的開關紀錄筆數

function actionAdminTransport()
{
    header('Cache-Control: no-store');
    $funcs = ['status', 'enable', 'disable'];
    $func = adminFunc() ?: 'status';
    if (!in_array($func, $funcs, true)) {
        adminUnknownFunc('admin_transport', $funcs);
    }
    if ($func === 'status') {
        adminRequire('admin_transport', 'read');
        sendJson(200, ['ok' => true, 'action' => 'admin_transport', 'func' => 'status'] + adminTransportStatus());
    }

    $u = adminRequire('admin_transport', 'write');
    if (!isset($_GET['transport']) && is_string($v = adminParam('transport'))) {
        $_GET['transport'] = $v;
    }
    $t = transportParam(false)[0];
    $base = ['action' => 'admin_transport', 'func' => $func, 'transport' => $t];
    if (!empty(TRANSPORTS[$t]['core'])) {
        sendJson(409, ['ok' => false] + $base + ['error' => 'Core transport is always open',
                       'message' => TRANSPORTS[$t]['title'] . '是核心運具，一律開放，不能' . ($func === 'enable' ? '另外開放' : '關閉')]);
    }
    $check = null;
    if ($func === 'enable') {
        $check = transportDbCall($t, 'open_check');
        if (!$check['ok']) {
            sendJson(409, ['ok' => false] + $base + ['error' => 'Open check failed', 'problems' => $check['problems'],
                           'message' => TRANSPORTS[$t]['title'] . '的資料還不完整，不能開放：' . implode('；', $check['problems']),
                           'summary' => $check['summary']]);
        }
    }
    try {
        $state = transportSetOpen($t, $func === 'enable', $u['username']);
    } catch (Throwable $e) {
        sendJson(500, ['ok' => false] + $base + ['error' => $e->getMessage()]);
    }
    sendJson(200, ['ok' => true] + $base + ['state' => $state] + ($check ? ['summary' => $check['summary']] : [])
                  + adminTransportStatus());
}

/** 運具對照表（面板的運具分頁用；admin_auth/me、login 回傳，不需要額外權限）：已提供的運具，依 TRANSPORTS 的順序 */
function adminTransportList()
{
    $out = [];
    foreach (transportImplementedList() as $t) {
        $out[] = ['transport' => $t, 'title' => TRANSPORTS[$t]['title'], 'core' => !empty(TRANSPORTS[$t]['core'])];
    }
    return $out;
}

/** 各運具的狀態：open（是否對外開放）、usable（資料庫可用）、listed（會出現在 public_info/init） */
function adminTransportStatus()
{
    $state = transportState();
    $out = [];
    foreach (TRANSPORTS as $t => $cfg) {
        $core = !empty($cfg['core']);
        [$usable, $st] = transportUsable($t);
        $open = transportOpen($t);
        $out[] = ['transport' => $t, 'title' => $cfg['title'], 'core' => $core, 'implemented' => transportImplemented($t),
                  'open' => $open, 'usable' => $usable, 'listed' => $open && $usable,
                  'db' => $st ? ['exists' => $st['exists'], 'fresh' => $st['fresh'], 'built_at' => $st['built_at'] ?? null,
                                 'pinned' => $st['pinned'] ?? null, 'failed' => !empty($st['failed'])] : null,
                  'changed_at' => $core ? null : ($state[$t]['changed_at'] ?? null),
                  'changed_by' => $core ? null : ($state[$t]['changed_by'] ?? null)];
    }
    return ['transports' => $out, 'history' => array_slice($state['history'] ?? [], 0, ADMIN_TRANSPORT_HISTORY_SHOW)];
}
