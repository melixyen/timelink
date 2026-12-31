---
name: holiday
description: 用後臺 PAT 直接連線，查詢、新增、修改、刪除網站的例假日（年度節日的日期與中英文名稱）。用戶要設定某一年的國定假日、補假、臨時放假，或查目前設了哪些時照做。
---

# 例假日的增刪改（連線操作後臺）

不必開後臺頁面，也不必改檔案或部署：直接呼叫 `/txapi/admin_holiday/…`，和後臺「例假日」頁是同一份資料，存好後下一次查詢就生效。
查詢時例假日用哪一種班表，規則在 `libs/txapi/holiday.php` 開頭的說明。

## 需要什麼

- 環境變數 `TDX_BASE`（站址）、`TDX_PAT`（後臺 PAT），由用戶提供，不寫進任何檔案，也不要印出來
- PAT 的帳號要有「例假日」（`admin_holiday`）的權限：查詢要讀取，增刪改要寫入

## 指令

參數可以用 JSON 或表單，都是 UTF-8。增刪改一律用 POST。

```bash
H="Authorization: Bearer $TDX_PAT"; J="Content-Type: application/json"
# 查全部（holidays）與快選名稱（names：中英文名稱，每年固定同一天的有 day＝MM-DD）
curl -sS -H "$H" "$TDX_BASE/txapi/admin_holiday/list"
# 新增一天
curl -sS -H "$H" -H "$J" -d '{"date":"2027-01-01","zh":"元旦","en":"New Year'"'"'s Day"}' "$TDX_BASE/txapi/admin_holiday/save"
# 修改：old_date 是原本的日期（只改名稱時和 date 一樣）
curl -sS -H "$H" -H "$J" -d '{"old_date":"2027-01-01","date":"2027-01-02","zh":"元旦","en":"New Year'"'"'s Day"}' "$TDX_BASE/txapi/admin_holiday/save"
# 刪除一天
curl -sS -H "$H" -H "$J" -d '{"date":"2027-01-02"}' "$TDX_BASE/txapi/admin_holiday/delete"
```

成功都回 `ok: true` 和改完之後的完整清單 `holidays`，不必再查一次。失敗回 `ok: false`，看狀態碼：

| 狀態 | 意思 | 怎麼辦 |
| --- | --- | --- |
| 400 | 日期不存在或格式不對（要 `YYYY-MM-DD`），或中英文名稱沒填、太長 | 照 `message` 改 |
| 401 | 沒帶 PAT、過期或被撤銷；主機拿掉了 `Authorization` | 改帶 `X-Admin-Token: <PAT>` 試一次，還是不行請用戶換一個 PAT |
| 403 | 帳號沒有這個權限 | 請用戶在後臺「帳號管理」的角色勾選，不要換別的方式繞過 |
| 404 | 要刪或要改的那一天不在清單裡 | 先 `list` 看現況 |
| 405 | 增刪改沒有用 POST | 改用 POST |
| 409 | 那一天已經有了 | 名稱一樣就不用再加；要改名稱就帶 `old_date` |

## 做法

1. 先 `list`，和要設定的比對，只送有差別的。一次一天，連假的每一天、補假各一筆；同一個假期的名稱可以一樣（例如春節）
2. 日期以行政院人事行政總處公布的當年度辦公日曆表為準，查不到或還沒公布就問用戶，不要推算農曆節日或補假
3. 平常的週末不用加（查詢本來就用當天的班表）。補班日目前沒有這個設定
4. 名稱優先用 `names` 裡的中英文；英文會給所有非中文介面顯示，不能省略
5. 刪除、或改掉用戶原本設好的日期之前，先列出來問過用戶；做完把最後的清單列給用戶看
