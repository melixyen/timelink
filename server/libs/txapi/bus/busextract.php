<?php
/**
 * 公車抽取（DEV_SPEC_BUS_INITIAL 第 7 節）：每個範圍的原始檔 → 中間檔 download/tdx.extract/bus/<範圍>.json。
 *
 * 中間檔只含 bus.sqlite 需要的欄位，列的欄位順序同 busdb.php 的 BUS_DB_TABLES：
 *   {version, scope, extracted_at, sources: {API: {path, size, sha1}}, tables: {表: {cols, rows}}}
 * 原始檔沒變（清單檔記的 sha1 和中間檔抽取時的相同）且格式版本相同的範圍不重抽（busExtractNeeded；不看修改時間，見第 10.1 節）。
 *
 * 抽取規則（第 8.1 節）：
 *   共同經營：同一個 SubRouteUID＋Direction 有多筆 StopOfRoute 時，StopUID 序列相同的合併成一個變體（業者記多個），
 *             不同的各成一個變體（依業者代碼排序編號 0、1…）並記品質旗標
 *   站序：照原值存，不要求連號；不連號記品質旗標
 *   班表：只存公告的內容；只有起站時間的班次沒有站間偏移樣式；KIN 的單日班表當成每天的班表（星期全開、忽略 SpecialDays）
 *   時間：分鐘數；同一班次後面的站時間比前一站早超過 12 小時視為跨午夜（+1440），其他倒退照原值並記品質旗標
 */

const BUS_EXTRACT_VERSION = 2;   // 中間檔格式或抽取規則改變時 +1（同步來的中間檔版本不同時改由原始檔重抽）（2：時刻範圍檢查、票價驗證）
const BUS_RULES_FILE = __DIR__ . '/data/bus_rt_rules.json';
const BUS_BASE_APIS = ['Route', 'StopOfRoute', 'Schedule', 'Operator'];   // 每個範圍必抓
const BUS_FARE_API = 'RouteFare';                                        // 只在 category=fare 時抓
const BUS_WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];   // bit 0＝星期日
const BUS_SINGLE_DAY_SCOPES = ['KIN'];   // TDX 只給當天班表的範圍（Melix 定案：當成每天的班表）

/** bus_rt_rules.json 整份（範圍、即時 API 的查法）；讀不到或沒有範圍丟例外 */
function busRtRules()
{
    static $j = null;
    if ($j === null) {
        $j = json_decode((string) @file_get_contents(BUS_RULES_FILE), true);
        if (!is_array($j) || empty($j['scopes'])) {
            throw new RuntimeException('Invalid bus rules: ' . BUS_RULES_FILE);
        }
    }
    return $j;
}

/** 範圍（bus_rt_rules.json）：代碼 => ['path' => TDX 範圍路徑, 'name' => 中文名] */
function busScopes()
{
    return busRtRules()['scopes'];
}

/** TDX 路徑（下載清單的鍵）：/v2/Bus/<API>/<範圍路徑> */
function busTdxPath($api, $scope)
{
    return '/v2/Bus/' . $api . '/' . busScopes()[$scope]['path'];
}

function busRawFile($api, $scope)
{
    return downloadFile('tdx', busTdxPath($api, $scope));
}

function busExtractDir()
{
    return DOWNLOAD_DIR . '/tdx.extract/bus';
}

function busExtractFile($scope)
{
    return busExtractDir() . '/' . $scope . '.json';
}

/** 範圍要用的原始檔 API；票價檔沒有時不擋抽取（查詢回 null），config 的範圍有票價檔時記品質旗標提示改設定 */
function busExtractApis($scope)
{
    return array_merge(BUS_BASE_APIS, [BUS_FARE_API]);
}

/** 原始檔的狀態：API => ['path', 'size', 'sha1'] 或 null（不存在）；$withSha1 為 false 時不算 sha1 */
function busExtractSourceStat($scope, callable $rawFile = null, $withSha1 = true)
{
    $rawFile = $rawFile ?? 'busRawFile';
    $out = [];
    foreach (busExtractApis($scope) as $api) {
        $f = $rawFile($api, $scope);
        clearstatcache(false, $f);
        if (!is_file($f)) {
            $out[$api] = null;
            continue;
        }
        $out[$api] = ['path' => busTdxPath($api, $scope), 'size' => filesize($f), 'sha1' => $withSha1 ? sha1_file($f) : null];
    }
    return $out;
}

/** 中間檔的表頭（不含 tables）；沒有或讀不到回 null */
function busExtractHead($scope)
{
    $f = busExtractFile($scope);
    if (!is_file($f)) {
        return null;
    }
    // 表頭在檔案開頭（tables 寫在最後），只讀前段
    $h = @fopen($f, 'rb');
    $buf = $h ? fread($h, 65536) : '';
    if ($h) {
        fclose($h);
    }
    $p = strpos($buf, ',"tables":');
    $j = $p === false ? null : json_decode(substr($buf, 0, $p) . '}', true);
    return is_array($j) ? $j : null;
}

/**
 * 要不要重抽（第 7 節、10.1 節）：中間檔不存在、格式版本不同、範圍的票價設定（bus_fare.json）改了，或清單檔記的原始檔 sha1 和中間檔抽取時的不同。
 * 只看清單檔、不看檔案修改時間（FTP 上傳通常不保留修改時間），也不在這裡算 sha1（查詢時的狀態檢查會呼叫）。
 * 原始檔在、清單檔卻沒有它的紀錄時回 source not in manifest（建檔時 busExtractAdopt 補算 sha1 寫進清單檔）。
 * $manifest：清單檔內容（null＝讀檔）。回傳原因（字串）或 null（不用重抽）
 */
function busExtractNeeded($scope, callable $rawFile = null, array $manifest = null)
{
    $head = busExtractHead($scope);
    if (!$head) {
        return 'extract not found';
    }
    if ((int) ($head['version'] ?? 0) !== BUS_EXTRACT_VERSION) {
        return 'extract version changed';
    }
    if (($head['fare_config'] ?? null) !== busFareConfigStamp($scope)) {
        return 'fare config changed';
    }
    $files = ($manifest ?? busManifest())['files'];
    $rawFile = $rawFile ?? 'busRawFile';
    foreach (busExtractApis($scope) as $api) {
        $exists = is_file($rawFile($api, $scope));
        $rec = $head['sources'][$api] ?? null;
        if (!$exists) {
            if ($rec !== null) {
                return 'source missing: ' . $api;
            }
            continue;
        }
        $sha1 = $files[busTdxPath($api, $scope)]['sha1'] ?? null;
        if ($sha1 === null) {
            return 'source not in manifest: ' . $api;
        }
        if ($rec === null || $sha1 !== ($rec['sha1'] ?? null)) {
            return 'source changed: ' . $api;
        }
    }
    return null;
}

/**
 * 原始檔在、清單檔卻沒有紀錄（例如手動放進來的檔）：算 sha1、大小寫進清單檔（建檔前呼叫）。回傳補上的 TDX 路徑
 */
function busExtractAdopt(callable $rawFile = null)
{
    $rawFile = $rawFile ?? 'busRawFile';
    $todo = [];
    $files = busManifest()['files'];
    foreach (array_keys(busScopes()) as $scope) {
        foreach (busExtractApis($scope) as $api) {
            $path = busTdxPath($api, $scope);
            $f = $rawFile($api, $scope);
            if (is_file($f) && empty($files[$path]['sha1'])) {
                $todo[$path] = $f;
            }
        }
    }
    if ($todo) {
        busManifestUpdate(function (array &$m) use ($todo) {
            foreach ($todo as $path => $f) {
                $m['files'][$path] = ($m['files'][$path] ?? []) + ['sha1' => sha1_file($f), 'size' => filesize($f), 'adopted_at' => time()];
            }
        });
    }
    return array_keys($todo);
}

/** 中間檔的戳記：格式版本、抽取時間、各原始檔 sha1、票價設定指紋（資料庫記下來，比對中間檔換了沒；不看檔案修改時間） */
function busExtractStamp(array $head)
{
    $src = [];
    foreach ($head['sources'] ?? [] as $api => $s) {
        $src[$api] = $s['sha1'] ?? null;
    }
    ksort($src);
    return sha1(json_encode([(int) ($head['version'] ?? 0), $head['extracted_at'] ?? null, $src, $head['fare_config'] ?? null]));
}

// ================================================================
// 抽取

/**
 * 抽取一個範圍，寫中間檔（先寫暫存檔再改名）。$rawFile($api, $scope) 可換原始檔位置（測試用）。
 * 必要的原始檔（BUS_BASE_APIS）缺少時丟 RuntimeException。
 * 回傳 ['scope', 'counts' => 表 => 列數, 'quality' => 旗標 => 筆數, 'errors' => 出錯的筆數, 'seconds', 'size']
 */
function busExtractScope($scope, callable $rawFile = null, $outFile = null)
{
    $t0 = microtime(true);
    $rawFile = $rawFile ?? 'busRawFile';
    $sources = busExtractSourceStat($scope, $rawFile);
    foreach (BUS_BASE_APIS as $api) {
        if ($sources[$api] === null) {
            throw new RuntimeException('Missing raw file: ' . $scope . ' ' . $api);
        }
    }
    $x = new BusExtract($scope, $rawFile);
    $x->operators();
    $x->routes();
    $x->stopOfRoute();
    $x->schedule();
    $x->fares($sources[BUS_FARE_API] !== null);
    $tables = $x->tables();

    $out = ['version' => BUS_EXTRACT_VERSION, 'scope' => $scope, 'extracted_at' => downloadFmtTime(time()), 'sources' => $sources,
            'fare_config' => busFareConfigStamp($scope), 'tables' => $tables];
    $outFile = $outFile ?? busExtractFile($scope);
    if (!is_dir(dirname($outFile))) {
        @mkdir(dirname($outFile), 0775, true);
    }
    $tmp = $outFile . '.tmp';
    $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || @file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $outFile)) {
        @unlink($tmp);
        throw new RuntimeException('Cannot write extract: ' . $outFile);
    }
    $counts = [];
    foreach ($tables as $t => $d) {
        $counts[$t] = count($d['rows']);
    }
    $q = [];
    foreach ($tables['quality']['rows'] as $r) {
        $q[$r[2]] = ($q[$r[2]] ?? 0) + 1;
    }
    return ['scope' => $scope, 'counts' => $counts, 'quality' => $q, 'errors' => $q['extract_record_error'] ?? 0,
            'seconds' => round(microtime(true) - $t0, 2), 'size' => strlen($json)];
}

/** 讀中間檔；格式不對丟例外 */
function busExtractLoad($scope, $file = null)
{
    $file = $file ?? busExtractFile($scope);
    $j = json_decode((string) @file_get_contents($file), true);
    if (!is_array($j) || (int) ($j['version'] ?? 0) !== BUS_EXTRACT_VERSION || ($j['scope'] ?? '') !== $scope || !isset($j['tables'])) {
        throw new RuntimeException('Invalid extract: ' . $file);
    }
    foreach ($j['tables'] as $t => $d) {
        if (!isset(BUS_DB_TABLES[$t]) || $d['cols'] !== array_keys(BUS_DB_TABLES[$t]['cols'])) {
            throw new RuntimeException('Extract columns do not match schema: ' . $scope . ' ' . $t);
        }
    }
    return $j;
}

/**
 * "HH:MM" → 分鐘；格式不對或超出範圍回 null。分 00–59；時 00–47（TDX 跨午夜的班次可能寫成 24 時以後，換算成 1440 以後的分鐘，
 * 輸出時刻時再取 24 小時內、另給分鐘數欄位，見 appBusHm）
 */
function busMinutes($t)
{
    if (!is_string($t) || !preg_match('/^(\d{1,2}):?(\d{2})$/', trim($t), $m) || (int) $m[2] > 59 || (int) $m[1] > 47) {
        return null;
    }
    return (int) $m[1] * 60 + (int) $m[2];
}

/** 首末班時刻：格式不對或超出範圍時記品質旗標並存 null（原樣存 HHMM 或 HH:MM，查詢時換算） */
function busClockOrNull($v, callable $flag)
{
    $v = busStr($v);
    if ($v !== null && busMinutes($v) === null) {
        $flag($v);
        return null;
    }
    return $v;
}

function busZh($v)
{
    return is_array($v) ? ($v['Zh_tw'] ?? null) : null;
}

function busEn($v)
{
    return is_array($v) ? ($v['En'] ?? null) : null;
}

function busStr($v)
{
    return $v === null || $v === '' ? null : (string) $v;
}

/**
 * 一個範圍的抽取狀態。各方法依序呼叫：operators → routes → stopOfRoute → schedule → fares → tables
 */
class BusExtract
{
    private $scope;
    private $rawFile;
    private $rows = [];
    private $routeSet = [];      // RouteUID => true
    private $subInfo = [];       // 'SubRouteUID|Direction' => [RouteUID, SubRoutes 的那筆]
    private $variants = [];      // 'SubRouteUID|Direction' => [['ops' => [..], 'uids' => [...], 'records' => [...]], …]
    private $seqIdx = [];        // 票價用：'SubRouteUID|Direction' => [['op', 'seq' => [[StopSequence, StopID], …]], …]
    private $cfgRoutes = [];     // 票價設定用：RouteUID => ['subroutes' => [key => [['op', 'seq' => [[序, StopID, 站名]…]]]]]
    private $stops = [];
    private $services = [];      // 正規化 JSON => service_id
    private $offsets = [];       // 正規化 JSON => offset_id

    public function __construct($scope, callable $rawFile)
    {
        $this->scope = $scope;
        $this->rawFile = $rawFile;
        foreach (array_keys(BUS_DB_TABLES) as $t) {
            if (!empty(BUS_DB_TABLES[$t]['extract'])) {
                $this->rows[$t] = [];
            }
        }
    }

    public function tables()
    {
        $this->rows['stop'] = array_values($this->stops);
        $out = [];
        foreach ($this->rows as $t => $rows) {
            $out[$t] = ['cols' => array_keys(BUS_DB_TABLES[$t]['cols']), 'rows' => $rows];
        }
        return $out;
    }

    private function quality($target, $flag, $detail = null)
    {
        $this->rows['quality'][] = [$this->scope, $target, $flag, $detail];
    }

    /** 子路線的首末班（平日、假日）；不合法的記 schedule_time_invalid 並存 null */
    private function busTimes($target, array $s)
    {
        $out = [];
        foreach (['FirstBusTime', 'LastBusTime', 'HolidayFirstBusTime', 'HolidayLastBusTime'] as $k) {
            $out[] = busClockOrNull($s[$k] ?? null, function ($v) use ($target, $k) {
                $this->quality($target, 'schedule_time_invalid', $k . '=' . $v);
            });
        }
        return $out;
    }

    /**
     * 逐筆處理原始檔；單筆出錯時撤掉這筆已寫入的列（不留半筆資料，例如有班次沒站間時間），記品質旗標後繼續（整個檔讀不了才丟例外）
     */
    private function each($api, callable $fn)
    {
        $file = ($this->rawFile)($api, $this->scope);
        $i = 0;
        busJsonEach($file, function ($r) use ($api, $fn, &$i) {
            $mark = array_map('count', $this->rows);
            try {
                $fn($r);
            } catch (Throwable $e) {
                foreach ($this->rows as $t => $rows) {
                    if (count($rows) > ($mark[$t] ?? 0)) {
                        array_splice($this->rows[$t], $mark[$t] ?? 0);
                    }
                }
                $this->quality($api . '#' . $i, 'extract_record_error', $e->getMessage());
            }
            $i++;
        });
        return $i;
    }

    public function operators()
    {
        $seen = [];
        $this->each('Operator', function ($r) use (&$seen) {
            $id = (string) $r['OperatorID'];
            if (isset($seen[$id])) {
                return;
            }
            $seen[$id] = true;
            $this->rows['operator'][] = [$this->scope, $id, busZh($r['OperatorName'] ?? null), busEn($r['OperatorName'] ?? null),
                busStr($r['OperatorPhone'] ?? null), busStr($r['OperatorUrl'] ?? null), busStr($r['OperatorCode'] ?? null)];
        });
    }

    public function routes()
    {
        $this->each('Route', function ($r) {
            $uid = (string) $r['RouteUID'];
            if (isset($this->routeSet[$uid])) {
                $this->quality($uid, 'route_duplicate');
                return;
            }
            $this->routeSet[$uid] = true;
            $ops = array_map(function ($o) { return (string) $o['OperatorID']; }, $r['Operators'] ?? []);
            $this->rows['route'][] = [$uid, $this->scope, busZh($r['RouteName'] ?? null), busEn($r['RouteName'] ?? null),
                busStr($r['DepartureStopNameZh'] ?? null), busStr($r['DepartureStopNameEn'] ?? null),
                busStr($r['DestinationStopNameZh'] ?? null), busStr($r['DestinationStopNameEn'] ?? null),
                isset($r['BusRouteType']) ? (int) $r['BusRouteType'] : null, implode(',', array_unique($ops))];
            foreach ($r['SubRoutes'] ?? [] as $s) {
                $this->subInfo[$s['SubRouteUID'] . '|' . (int) ($s['Direction'] ?? 0)] = [$uid, $s];
            }
            $text = [busStr($r['TicketPriceDescriptionZh'] ?? null), busStr($r['TicketPriceDescriptionEn'] ?? null),
                     busStr($r['FareBufferZoneDescriptionZh'] ?? null), busStr($r['FareBufferZoneDescriptionEn'] ?? null)];
            if (array_filter($text, 'is_string')) {
                $this->rows['fare_text'][] = array_merge([$uid], $text);
            }
        });
    }

    public function stopOfRoute()
    {
        $groups = [];
        // 串流時只留需要的欄位（整筆保留時 THB 要 200 MB 以上）：站 [序號, StopUID, StopID, 中文站名, 上下車限制]
        $this->each('StopOfRoute', function ($r) use (&$groups) {
            $stops = [];
            foreach ($r['Stops'] ?? [] as $st) {
                $this->addStop($st);
                $stops[] = [(int) $st['StopSequence'], (string) $st['StopUID'], (string) ($st['StopID'] ?? ''), busZh($st['StopName'] ?? null),
                            isset($st['StopBoarding']) ? (int) $st['StopBoarding'] : null];
            }
            usort($stops, function ($a, $b) { return $a[0] - $b[0]; });
            $ops = array_map(function ($o) { return (string) $o['OperatorID']; }, $r['Operators'] ?? []);
            $key = $r['SubRouteUID'] . '|' . (int) $r['Direction'];
            $groups[$key][] = ['route' => (string) $r['RouteUID'], 'ops' => $ops, 'stops' => $stops,
                               'route_name' => $r['RouteName'] ?? null, 'sub_name' => $r['SubRouteName'] ?? null];
        });
        foreach ($groups as $key => $list) {
            [$subUid, $dir] = explode('|', $key);
            $dir = (int) $dir;
            // StopUID 序列相同的合併
            $vars = [];
            foreach ($list as $g) {
                $sig = implode(',', array_map(function ($s) { return $s[0] . ':' . $s[1]; }, $g['stops']));
                if (!isset($vars[$sig])) {
                    $vars[$sig] = ['ops' => [], 'item' => $g];
                }
                $vars[$sig]['ops'] = array_values(array_unique(array_merge($vars[$sig]['ops'], $g['ops'])));
            }
            $vars = array_values($vars);
            usort($vars, function ($a, $b) { return strcmp(implode(',', $a['ops']), implode(',', $b['ops'])); });
            if (count($vars) > 1) {
                $this->quality($key, 'cooperate_seq_diff', count($vars) . ' 個變體（業者 ' . implode('／', array_map(function ($v) {
                    return implode(',', $v['ops']);
                }, $vars)) . '）');
            }
            $this->variants[$key] = array_map(function ($v) { return $v['ops']; }, $vars);

            $info = $this->subInfo[$key] ?? null;
            $routeUid = $info[0] ?? $list[0]['route'];
            if (!$info) {
                $this->quality($key, 'subroute_not_in_route');
            }
            if (!isset($this->routeSet[$routeUid])) {
                $this->routeSet[$routeUid] = true;
                $this->quality($routeUid, 'route_missing', '由 StopOfRoute 補路線名稱');
                $rn = $list[0]['route_name'];
                $this->rows['route'][] = [$routeUid, $this->scope, busZh($rn), busEn($rn), null, null, null, null, null,
                    implode(',', $vars[0]['ops'])];
            }
            foreach ($vars as $vi => $v) {
                $g = $v['item'];
                $s = $info[1] ?? [];
                $name = $s['SubRouteName'] ?? $g['sub_name'];
                $this->rows['subroute'][] = [$subUid, $dir, $vi, $routeUid, implode(',', $v['ops']), busZh($name), busEn($name),
                    ...$this->busTimes($key, $s)];
                $prev = null;
                $gap = false;
                foreach ($g['stops'] as $st) {
                    if ($prev !== null && $st[0] !== $prev + 1) {
                        $gap = true;
                    }
                    $prev = $st[0];
                    $this->rows['seq'][] = [$subUid, $dir, $vi, $st[0], $st[1], $st[4]];
                }
                if ($gap || ($g['stops'] && $g['stops'][0][0] !== 1)) {
                    $this->quality($key . ($vi ? '#' . $vi : ''), 'seq_gap');
                }
            }
            // 票價用的站序：每筆 StopOfRoute 一個（共同經營各家 StopID 不同）
            foreach ($list as $g) {
                $op = $g['ops'][0] ?? '';
                $this->seqIdx[$key][] = ['op' => $op, 'seq' => array_map(function ($s) { return [$s[0], $s[2]]; }, $g['stops'])];
                if (!busFareNeedsTdx($this->scope)) {
                    $this->cfgRoutes[$routeUid]['subroutes'][$key][] = ['op' => $op, 'seq' => array_map(function ($s) {
                        return [$s[0], $s[2], $s[3]];
                    }, $g['stops'])];
                }
            }
        }
        foreach ($this->subInfo as $key => [$routeUid, $s]) {
            if (!isset($groups[$key])) {
                [$subUid, $dir] = explode('|', $key);
                $this->quality($key, 'subroute_no_stops');
                $name = $s['SubRouteName'] ?? null;
                $this->rows['subroute'][] = [$subUid, (int) $dir, 0, $routeUid, implode(',', array_map('strval', $s['OperatorIDs'] ?? [])),
                    busZh($name), busEn($name), ...$this->busTimes($key, $s)];
            }
        }
    }

    /** 站牌以第一次出現的為準；之後同一站牌的記錄只補前面缺的欄位（座標、名稱等），不覆寫 */
    private function addStop(array $st)
    {
        $uid = (string) $st['StopUID'];
        $p = $st['StopPosition'] ?? [];
        $lat = isset($p['PositionLat']) ? (int) round($p['PositionLat'] * 100000) : null;
        $lon = isset($p['PositionLon']) ? (int) round($p['PositionLon'] * 100000) : null;
        $row = [$uid, $this->scope, busStr($st['StopID'] ?? null), busStr($st['StationID'] ?? null),
            busZh($st['StopName'] ?? null), busEn($st['StopName'] ?? null), $lat ?: null, $lon ?: null,
            busStr($st['LocationCityCode'] ?? null)];
        if (!isset($this->stops[$uid])) {
            $this->stops[$uid] = $row;
            return;
        }
        $cur = &$this->stops[$uid];
        if ($cur[6] === null || $cur[7] === null) {   // 座標成對補
            [$cur[6], $cur[7]] = [$row[6], $row[7]];
        }
        foreach ([2, 3, 4, 5, 8] as $i) {
            if ($cur[$i] === null || $cur[$i] === '') {
                $cur[$i] = $row[$i];
            }
        }
    }

    /** 班表所屬的變體：只有一個變體時是 0；多個時依業者對，對不到用 0 並記旗標 */
    private function variantOf($key, $op)
    {
        $vars = $this->variants[$key] ?? null;
        if (!$vars) {
            return 0;
        }
        if (count($vars) === 1) {
            return 0;
        }
        foreach ($vars as $i => $ops) {
            if ($op !== null && in_array($op, $ops, true)) {
                return $i;
            }
        }
        $this->quality($key, 'schedule_variant_unmatched', '業者 ' . $op);
        return 0;
    }

    /** 服務日 → service_id（範圍內相同的共用） */
    private function service($sd, $special, $singleDay)
    {
        $mask = null;
        $hol = null;
        $tag = null;
        if ($singleDay) {
            $mask = 127;
            $special = null;
        } elseif (is_array($sd)) {
            $mask = 0;
            foreach (BUS_WEEKDAYS as $i => $d) {
                if (!empty($sd[$d])) {
                    $mask |= 1 << $i;
                }
            }
            $hol = isset($sd['NationalHolidays']) ? (int) $sd['NationalHolidays'] : null;
            $tag = busStr($sd['ServiceTag'] ?? null);
        }
        $sp = null;
        if ($special) {
            $sp = [];
            foreach ($special as $d) {
                $sp[] = array_intersect_key($d, array_flip(['Dates', 'DatePeriod', 'ServiceStatus', 'Description']));
            }
        }
        $row = [$mask, $hol, $tag, $sp === null ? null : json_encode($sp, JSON_UNESCAPED_UNICODE)];
        $k = json_encode($row, JSON_UNESCAPED_UNICODE);
        if (!isset($this->services[$k])) {
            $id = $this->scope . ':' . (count($this->services) + 1);
            $this->services[$k] = $id;
            $this->rows['service'][] = array_merge([$id, $this->scope], $row);
        }
        return $this->services[$k];
    }

    public function schedule()
    {
        $singleDay = in_array($this->scope, BUS_SINGLE_DAY_SCOPES, true);
        $firstOnly = 0;
        $trips = 0;
        $dates = [];
        $order = [];
        $n = $this->each('Schedule', function ($r) use ($singleDay, &$firstOnly, &$trips, &$dates, &$order) {
            $dir = (int) ($r['Direction'] ?? 0);
            $subUid = (string) $r['SubRouteUID'];
            $key = $subUid . '|' . $dir;
            $op = isset($r['OperatorID']) ? (string) $r['OperatorID'] : null;
            if (!isset($this->variants[$key]) && !isset($this->subInfo[$key])) {
                $this->quality($key, 'schedule_subroute_missing');
            }
            $vi = $this->variantOf($key, $op);
            foreach ($r['Timetables'] ?? [] as $t) {
                $st = $t['StopTimes'] ?? [];
                usort($st, function ($a, $b) { return (int) $a['StopSequence'] - (int) $b['StopSequence']; });
                if (!$st) {
                    continue;
                }
                if ($singleDay) {
                    foreach ($t['SpecialDays'] ?? [] as $d) {
                        foreach ($d['Dates'] ?? [] as $dt) {
                            $dates[$dt] = true;
                        }
                    }
                }
                $sid = $this->service($t['ServiceDay'] ?? null, $t['SpecialDays'] ?? null, $singleDay);
                [$dep, $offset, $bad] = $this->offsets($st);
                if ($dep === null) {
                    $this->quality($key, 'schedule_time_invalid', json_encode($st[0]['DepartureTime'] ?? null));
                    continue;
                }
                if ($bad) {
                    $order[$key] = true;
                }
                if ($offset === null) {
                    $firstOnly++;
                }
                $trips++;
                $this->rows['trip'][] = [$subUid, $dir, $vi, $op, $sid, $dep, (int) $st[0]['StopSequence'], $offset,
                    busStr($t['TripID'] ?? null), isset($t['IsLowFloor']) ? (int) (bool) $t['IsLowFloor'] : null];
            }
            foreach ($r['Frequencys'] ?? [] as $f) {
                $s = busMinutes($f['StartTime'] ?? null);
                $e = busMinutes($f['EndTime'] ?? null);
                if ($s === null || $e === null) {
                    $this->quality($key, 'schedule_time_invalid', json_encode([$f['StartTime'] ?? null, $f['EndTime'] ?? null]));
                    continue;
                }
                if ($e < $s) {
                    $e += 1440;
                }
                $sid = $this->service($f['ServiceDay'] ?? null, $f['SpecialDays'] ?? null, $singleDay);
                $this->rows['freq'][] = [$subUid, $dir, $vi, $op, $sid, $s, $e,
                    isset($f['MinHeadwayMins']) ? (int) $f['MinHeadwayMins'] : null, isset($f['MaxHeadwayMins']) ? (int) $f['MaxHeadwayMins'] : null];
            }
        });
        foreach (array_keys($order) as $key) {
            $this->quality($key, 'schedule_time_order', '班次內站間時間倒退（照原值存）');
        }
        if ($n === 0 || ($trips === 0 && !$this->rows['freq'])) {
            $this->quality($this->scope, 'schedule_none', 'Schedule ' . $n . ' 筆');
        }
        if ($firstOnly) {
            $this->quality($this->scope, 'schedule_first_stop_only', $firstOnly . '／' . $trips . ' 班只有起站時間');
        }
        if ($singleDay) {
            ksort($dates);
            $this->quality($this->scope, 'schedule_single_day', '單日班表（' . implode('、', array_keys($dates)) . '）當成每天的班表');
        }
    }

    /**
     * 一個班次的起站發車時間與站間偏移樣式。回傳 [起站分鐘, offset_id 或 null（只有起站時間）, 有沒有倒退]
     * 樣式：[[站序, 離站偏移], …]；到站與離站不同的站 [站序, 到站偏移, 離站偏移]
     */
    private function offsets(array $st)
    {
        $first = null;
        $prev = null;
        $add = 0;
        $bad = false;
        $pat = [];
        foreach ($st as $s) {
            $arr = busMinutes($s['ArrivalTime'] ?? null);
            $dep = busMinutes($s['DepartureTime'] ?? null);
            $arr = $arr ?? $dep;
            $dep = $dep ?? $arr;
            if ($dep === null) {
                return [null, null, false];
            }
            if ($prev !== null && $arr + $add < $prev - 720) {
                $add += 1440;
            }
            $arr += $add;
            $dep += $add;
            if ($dep < $arr - 720) {
                $dep += 1440;   // 到站在午夜前、離站在午夜後
            }
            if ($prev !== null && $arr < $prev) {
                $bad = true;
            }
            $prev = $dep;
            if ($first === null) {
                $first = $dep;
            }
            $seq = (int) $s['StopSequence'];
            $pat[] = $arr === $dep ? [$seq, $dep - $first] : [$seq, $arr - $first, $dep - $first];
        }
        if (count($pat) < 2) {
            return [$first, null, false];
        }
        $k = json_encode($pat);
        if (!isset($this->offsets[$k])) {
            $id = $this->scope . ':' . (count($this->offsets) + 1);
            $this->offsets[$k] = $id;
            $this->rows['trip_offset'][] = [$id, $this->scope, $k];
        }
        return [$first % 1440, $this->offsets[$k], $bad];
    }

    public function fares($hasFile)
    {
        $tdx = busFareNeedsTdx($this->scope);
        if (!$tdx) {
            $f = busFareFormatConfig($this->scope, $this->cfgRoutes);
            $this->addFare($f);
            if ($hasFile) {
                $n = 0;
                $this->each(BUS_FARE_API, function ($r) use (&$n) {
                    if (array_filter($r['SectionFares'] ?? $r['ODFares'] ?? $r['StageFares'] ?? [])) {
                        $n++;
                    }
                });
                if ($n) {
                    $this->quality($this->scope, 'fare_config_has_tdx_data', 'RouteFare 有 ' . $n . ' 筆資料，設定是 config，請確認是否改設定');
                }
            }
            return;
        }
        if (!$hasFile) {
            $this->quality($this->scope, 'fare_missing', '沒有 RouteFare，票價查詢回 null');
            return;
        }
        $this->each(BUS_FARE_API, function ($r) {
            $f = busFareFormatTdx($this->scope, $r, $this->seqIdx);
            if (($e = busFareRoundTrip($f, $this->seqIdx)) !== null) {
                // 轉換後還原不出官方原值：這條子路線的票價不採用（不拿轉換有誤的資料去算）
                $f['quality'][] = ['fare_roundtrip_mismatch', $f['route'][2], $e];
                $f = busFareMarkUnverified($f, 'roundtrip_mismatch');
            }
            $this->addFare($f);
        });
    }

    private function addFare(array $f)
    {
        $rows = isset($f['route'][0]) && is_array($f['route'][0]) ? $f['route'] : [$f['route']];
        foreach ($rows as $r) {
            $this->rows['fare_route'][] = $r;
        }
        foreach (['section' => 'fare_section', 'matrix' => 'fare_matrix', 'raw' => 'fare_raw'] as $k => $t) {
            foreach ($f[$k] ?? [] as $r) {
                $this->rows[$t][] = $r;
            }
        }
        foreach ($f['quality'] ?? [] as $q) {
            $this->quality($q[1], $q[0], $q[2] ?? null);
        }
    }
}
