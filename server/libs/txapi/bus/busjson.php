<?php
/**
 * 公車原始檔的串流讀取：TDX 的回應是一個 JSON 陣列，最大的檔（TAO RouteFare）約 159 MB，
 * 整包 json_decode 會用掉數 GB 記憶體，所以一次只解一筆（陣列的一個元素）。
 *
 *   busJsonEach($file, function (array $row, int $i) { … });   逐筆處理，回傳筆數
 *   busJsonFingerprint($file)                                   內容指紋（去掉 UpdateTime、VersionID 後的 sha1）
 */

const BUS_JSON_CHUNK = 1048576;   // 每次讀 1 MB

/**
 * 逐筆讀 JSON 陣列的元素（物件）。檔案不是陣列、或元素解析失敗時丟 RuntimeException（訊息帶第幾筆）。
 * $fn 回傳 false 時提早結束。$chunkSize 是每次讀的位元組數（測試用）。回傳處理的筆數
 */
function busJsonEach($file, callable $fn, $chunkSize = BUS_JSON_CHUNK)
{
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        throw new RuntimeException('Cannot open ' . $file);
    }
    try {
        $depth = 0;          // 目前的巢狀深度（陣列本身是 1）
        $inStr = false;
        $esc = false;
        $buf = '';           // 目前元素已讀到的內容
        $n = 0;
        $started = false;
        while (!feof($fh)) {
            $chunk = fread($fh, $chunkSize);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $len = strlen($chunk);
            $from = 0;       // 這個 chunk 屬於目前元素的起點
            $i = 0;
            while ($i < $len) {
                if ($inStr) {
                    if ($esc) {
                        // 上一個 chunk 結尾是反斜線：這個 chunk 的第一個字元被跳脫
                        $esc = false;
                        $i++;
                        continue;
                    }
                    // 字串內只找引號與跳脫字元
                    $j = $i + strcspn($chunk, "\"\\", $i);
                    if ($j >= $len) {
                        break;
                    }
                    if ($chunk[$j] === '\\') {
                        // 跳過被跳脫的下一個字元（可能在下一個 chunk）
                        if ($j + 1 < $len) {
                            $i = $j + 2;
                        } else {
                            $esc = true;
                            $i = $len;
                        }
                        continue;
                    }
                    $inStr = false;
                    $i = $j + 1;
                    continue;
                }
                $j = $i + strcspn($chunk, "\"[]{}", $i);
                if ($j >= $len) {
                    break;
                }
                $c = $chunk[$j];
                if ($c === '"') {
                    $inStr = true;
                } elseif ($c === '[' || $c === '{') {
                    if ($depth === 0) {
                        if ($c !== '[') {
                            throw new RuntimeException('Not a JSON array: ' . $file);
                        }
                        $started = true;
                    } elseif ($depth === 1) {
                        $buf = '';
                        $from = $j;
                    }
                    $depth++;
                } else {   // ] 或 }
                    $depth--;
                    if ($depth === 1) {
                        $buf .= substr($chunk, $from, $j + 1 - $from);
                        $row = json_decode($buf, true);
                        if (!is_array($row)) {
                            throw new RuntimeException('Invalid JSON element #' . $n . ' in ' . $file . ': ' . json_last_error_msg());
                        }
                        $buf = '';
                        if ($fn($row, $n++) === false) {
                            return $n;
                        }
                        $from = $j + 1;
                    } elseif ($depth === 0) {
                        return $n;
                    }
                }
                $i = $j + 1;
            }
            if ($depth >= 2) {
                $buf .= substr($chunk, $from);
            }
        }
        if (!$started) {
            throw new RuntimeException('Not a JSON array: ' . $file);
        }
        if ($depth !== 0) {
            throw new RuntimeException('Truncated JSON: ' . $file);
        }
        return $n;
    } finally {
        fclose($fh);
    }
}

/**
 * 內容指紋：去掉每筆的 UpdateTime、VersionID 後的 sha1（TDX 換版本號時這兩個欄位會變、內容不一定變）。
 * 串流計算；每次處理到 buffer 裡最後一個「{」之前（欄位與值之間不會有「{」，所以不會切斷要去掉的欄位）
 */
function busJsonFingerprint($file)
{
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        return null;
    }
    $ctx = hash_init('sha1');
    $re = '/"(?:UpdateTime|VersionID)"\s*:\s*(?:"[^"]*"|-?\d+)\s*,?/';
    $carry = '';
    while (!feof($fh)) {
        $chunk = fread($fh, BUS_JSON_CHUNK);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $buf = $carry . $chunk;
        $cut = strrpos($buf, '{');
        if ($cut === false || $cut === 0) {
            $carry = $buf;
            continue;
        }
        hash_update($ctx, preg_replace($re, '', substr($buf, 0, $cut)));
        $carry = substr($buf, $cut);
    }
    fclose($fh);
    hash_update($ctx, preg_replace($re, '', $carry));
    return hash_final($ctx);
}
