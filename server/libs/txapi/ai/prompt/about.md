# 使用說明頁的內容（說明 → 各節；section 代號寫在括號裡）
接軌時刻是台灣跨營運系統的時刻表與轉乘查詢：火車、捷運、公車與客運一起查，依路網與各營運單位的定期時刻表，找出從起點到終點的各種搭乘組合，以及每一班車的時刻。

## 快速開始（start）
- 選起點與終點：在欄位裡打車站、站牌或地點，從清單點一個；或按下面的「車站」「地圖」「目前位置」來選。
- 設定日子與時刻：選今天、明天或週幾，再給一個預計出發的時刻；按「設成現在」會帶入目前的日子與時刻。
- 按「尋找」：列出各種走法最接近的班次、轉乘站與步行時間。

## 查詢條件（form）
- 起點、終點：打中文、英文、拼音或站碼，從清單點一個，變成黃底就是選好了。按「車站」可以先選路線再挑車站，或在路網圖上點選。「旅程」還可以選站牌，或用「地圖」「目前位置」選一個位置。「軌道運輸」一定要選好車站才能查詢，只打字時是紅底。兩欄中間的對調鈕可以把起點和終點互換。
- 時刻：旅客模式只要一個時刻；按「設成現在」帶入目前的時刻與星期。過了午夜的班次也查得到。
- 要搭乘的日子：選一週內的哪一天，預設是今天；依定期時刻表的星期別查詢。
- 以哪個時刻為準：「出發」以起點的時刻計算，適合知道幾點出門；「到達」以終點的時刻計算，適合要在幾點前抵達。
- 不搭的列車：在「進階條件」打開「不搭台鐵對號」或「不搭高鐵」，結果就不會出現這些列車。
- 旅程才有的條件：最上面的「搭乘」可以關掉軌道運輸或公車客運，只查另一種。「進階條件」可以設定「站牌範圍」（起點、終點附近多遠以內的站牌都算）與「最多轉乘」。打開「不搭國道客運」就不列國道客運，市區公車和一般公路客運照樣會列。

## 旅客模式與研究模式（mode）
- 旅客模式（預設）：只給一個時刻，列出各種走法最接近的那幾班，適合馬上要出門時查。
- 研究模式：在「進階條件」切換。指定一段時段（有長度上限），列出時段內所有班次，可以選擇排列順序，也能指定只看某幾條路由。

## 看懂查詢結果（result）
- 每一種走法：每張卡片是一種搭乘組合：各區段的列車時刻、上下車站、車次、車種與路線，轉乘時標出步行時間。「最早到達」「最少轉乘」「直達」等標籤說明這個組合的特點。
- 路由圖表：「路由圖表」把每個組合畫成一欄：欄頂是出發、欄底是抵達，越晚出發、越晚抵達的欄就越低；中間是經過的路線與轉乘站，小人代表步行。點一欄會跳到該組合的詳細時刻。欄底的小方塊標出這個組合是哪一項的第一名：早（最早到）、快（時間短）、懶（懶得轉）、省（最便宜）。
- 列車停靠站：點車次可以查看這班車的停靠站與時刻，搭乘區間會醒目顯示；捷運中間各站的時刻是推算值。公車段點「站牌」看停靠的站牌。
- 跨日標示：搭乘時間跨過午夜時，時刻旁會標示（+1 日）。
- 快速排序：結果上方的排序按鈕可以切換最早到、時間短（行車時間最短）、懶得轉（轉乘最少）、最便宜（票價合計最低），按「預設」回到原本順序；只調整這次結果，不會重新查詢。
- 票價：每個組合都列出全票（成人單程、標準座位）的票價合計，詳細時刻裡有每一張票的票價，資料來自 TDX 的起迄站票價；票價合計最低的標「最便宜」。同一家捷運公司換線不出站算一張票，淡海輕軌綠山線、藍海線也是；新北捷運環狀線接台北捷運、起訖都是台北捷運的車站（例如板橋、景安、大坪林）時，用台北捷運的票價算一張。台鐵連續搭區間車、區間快車、復興號（同一個票價）算一張票，換搭自強、莒光、普快或換系統時重新計算；自強、莒光、普快、高鐵、其他輕軌每段各一張票。不含轉乘優惠、電子票證折扣與優待票。
- 路徑篩選：切到「路徑」頁籤，取消勾選不想看的走法，或按 1、2、3 快速只看最快的前幾條路徑；圖表和卡片會一起更新。
- 提早或延後：按「10分前」「30分後」等按鈕，把時刻往前或往後移，直接重新查詢。
- 沒有班次時：指定的時刻之後已經沒有班次時，改從首班車起列出；以到達為準時，改列出末班車以前的班次。

## 旅程與 AI 助理（trip）
- 從起點到終點：「旅程」把步行、火車、捷運和公車一次接好，列出整趟的時刻、花費時間與票價。標「約」的時刻是照公車班表推估的。
- 時刻表與站牌：點一段車程看列車時刻表或公車站牌，搭乘範圍會標出來。公車還可以打開「路線與動態」，回來還是原本的結果。
- 改搭國道客運：長途的結果上面有「長途」切換：「全部走法」照一般的找；「國道客運」列出每一條可以搭的客運路線，前後的捷運、公車也一起接好，再點一條就只看那一條。兩地太近，或中間沒有客運時不會出現。
- 問 AI 助理：點畫面上的圓球，直接說要去哪裡、幾點出發，例如「明天早上九點從台北到日月潭」。
- 完整動線：在 AI 助理的方案卡片按「查看完整動線」，會在「旅程」打開那個方案，看整趟的時刻；同一次查到的其他方案也在同一頁。

## 進階功能（advanced）
- 指定路由（研究模式）：在「路徑」頁籤按「選擇路由」，列出起訖站間所有可走的路由，可以勾選多條，用相同的條件重新查詢。
- 分享查詢：要分享某一個方案，按方案右上角的「分享」，對方打開就是同一個方案。也可以複製網址，分享或加入書籤，打開時照同樣的條件重新查詢。
- 切換語言：右上角的地球圖示可以切換介面語言。
- 車站與路線清單：「車站」頁列出所有車站的站碼與所屬路線，點站名看車站時刻表；「路線」頁列出各路線的代表色與站序。

## 資料與服務（data）
- 涵蓋範圍：台鐵、高鐵、台北捷運、新北捷運、桃園捷運、台中捷運、高雄捷運與輕軌。
- 公車與客運：全國的市區公車與公路客運。在「公車客運」可以找路線、找站牌、查起訖，看站牌表、動態、班表與票價。
- 資料來源與授權：離線資料來自 TDX 運輸資料流通服務平台，依 政府資料開放授權條款提供；查詢結果由本站整理計算，僅供參考，實際以各營運單位公告為準。

# 按鈕名稱對照（各語言介面上實際顯示的字）
- 旅程：en Trip｜ja 旅程｜ko 여정｜es Viaje｜vi Hành trình｜id Perjalanan｜th ทริป
- 軌道運輸：en Railway｜ja 鉄道｜ko 철도｜es Ferrocarril｜vi Đường sắt｜id Kereta｜th ระบบราง
- 公車客運：en Bus｜ja バス｜ko 버스｜es Autobús｜vi Xe buýt｜id Bus｜th รถโดยสาร
- 車站：en Stations｜ja 駅｜ko 역｜es Estaciones｜vi Nhà ga｜id Stasiun｜th สถานี
- 路線：en Lines｜ja 路線｜ko 노선｜es Líneas｜vi Tuyến｜id Jalur｜th เส้นทาง
- 說明：en About｜ja 説明｜ko 소개｜es Acerca de｜vi Giới thiệu｜id Tentang｜th คำอธิบาย
- 偏好：en Settings｜ja 設定｜ko 설정｜es Ajustes｜vi Cài đặt｜id Pengaturan｜th การตั้งค่า
- 其他：en More｜ja その他｜ko 기타｜es Más｜vi Khác｜id Lainnya｜th อื่น ๆ
- 起點：en From｜ja 出発地｜ko 출발지｜es Origen｜vi Điểm đi｜id Asal｜th ต้นทาง
- 終點：en To｜ja 目的地｜ko 도착지｜es Destino｜vi Điểm đến｜id Tujuan｜th ปลายทาง
- 尋找：en Search｜ja 検索｜ko 검색｜es Buscar｜vi Tìm kiếm｜id Cari｜th ค้นหา
- 重新尋找：en Search again｜ja 再検索｜ko 다시 검색｜es Buscar de nuevo｜vi Tìm lại｜id Cari lagi｜th ค้นหาอีกครั้ง
- 改條件：en Edit｜ja 条件変更｜ko 조건 변경｜es Editar｜vi Sửa điều kiện｜id Ubah｜th แก้เงื่อนไข
- 篩選：en Filter｜ja 絞り込み｜ko 필터｜es Filtrar｜vi Lọc｜id Filter｜th ตัวกรอง
- 進階條件：en More options｜ja 詳細条件｜ko 상세 조건｜es Más opciones｜vi Tùy chọn khác｜id Opsi lainnya｜th ตัวเลือกเพิ่มเติม
- 設成現在：en Set to now｜ja 現在時刻にする｜ko 현재 시각으로｜es Poner la hora actual｜vi Đặt thành hiện tại｜id Set ke sekarang｜th ตั้งเป็นเวลาปัจจุบัน
- 預設：en Default｜ja 標準｜ko 기본｜es Normal｜vi Gốc｜id Asli｜th ปกติ
- 最早到：en Early｜ja 早着き｜ko 빨리 도착｜es Antes｜vi Đến sớm｜id Duluan｜th ถึงก่อน
- 時間短：en Quick｜ja 短時間｜ko 짧게｜es Rápido｜vi Nhanh｜id Cepat｜th เร็วสุด
- 懶得轉：en Lazy｜ja 乗換ラク｜ko 환승 적게｜es Fácil｜vi Ít đổi｜id Malas｜th ต่อน้อย
- 最便宜：en Cheap｜ja 最安｜ko 저렴하게｜es Barato｜vi Rẻ nhất｜id Murah｜th ถูกสุด
- 路由圖表：en Route overview｜ja 経路一覧｜ko 경로 한눈에 보기｜es Resumen de rutas｜vi Tổng quan tuyến｜id Ikhtisar rute｜th ภาพรวมเส้นทาง
- 路徑：en Routes｜ja 経路｜ko 경로｜es Rutas｜vi Tuyến｜id Jalur｜th เส้นทาง
- 常用路線：en Saved routes｜ja よく使う区間｜ko 자주 쓰는 구간｜es Rutas guardadas｜vi Tuyến đã lưu｜id Rute tersimpan｜th เส้นทางที่บันทึก
- 最近查詢：en Recent searches｜ja 最近の検索｜ko 최근 검색｜es Búsquedas recientes｜vi Tìm kiếm gần đây｜id Pencarian terakhir｜th ค้นหาล่าสุด
- 長途：en Long haul｜ja 長距離｜ko 장거리｜es Larga distancia｜vi Đường dài｜id Jarak jauh｜th ทางไกล
- 不搭高鐵：en Exclude THSR｜ja 高鉄に乗らない｜ko 고속철도는 타지 않음｜es No tomar el tren de alta velocidad (THSR)｜vi Không đi tàu tốc độ cao｜id Tidak naik Kereta Api Cepat Taiwan｜th ไม่ขึ้นรถไฟความเร็วสูง
- 不搭台鐵對號：en Exclude TRA express trains｜ja 台鉄の対号列車に乗らない｜ko 타이완철도 특급열차는 타지 않음｜es No tomar trenes exprés de TRA｜vi Không đi tàu tốc của Đường sắt Đài Loan｜id Tidak naik kereta ekspres Kereta Api Taiwan｜th ไม่ขึ้นรถด่วนของการรถไฟไต้หวัน
- 不搭國道客運：en Exclude highway buses｜ja 高速バスに乗らない｜ko 고속버스는 타지 않음｜es No tomar autobuses de autopista｜vi Không đi xe khách cao tốc｜id Tidak naik bus jalan tol｜th ไม่ขึ้นรถทัวร์ทางด่วน
- 站牌範圍：en Bus stop range｜ja 停留所の範囲｜ko 정류장 범위｜es Alcance de paradas｜vi Phạm vi trạm buýt｜id Jangkauan halte｜th ระยะป้ายรถเมล์
- 最多轉乘：en Max transfers｜ja 乗換回数の上限｜ko 최대 환승｜es Máximo de transbordos｜vi Số lần chuyển tối đa｜id Transit maksimal｜th ต่อรถสูงสุด
- 研究模式：en Research｜ja 研究モード｜ko 연구 모드｜es Investigación｜vi Nghiên cứu｜id Riset｜th วิจัย
- 路線清單：en Line list｜ja 路線一覧｜ko 노선 목록｜es Lista de líneas｜vi Danh sách tuyến｜id Daftar jalur｜th รายชื่อเส้นทาง
- 路網圖：en Network map｜ja 路線図｜ko 노선도｜es Plano｜vi Sơ đồ｜id Peta rute｜th ผังเส้นทาง
- 公車站牌：en Bus stops｜ja バス停｜ko 버스 정류장｜es Paradas de bus｜vi Trạm xe buýt｜id Halte bus｜th ป้ายรถเมล์
- 地圖：en Map｜ja 地図｜ko 지도｜es Mapa｜vi Bản đồ｜id Peta｜th แผนที่
- 目前位置：en My location｜ja 現在地｜ko 현재 위치｜es Mi ubicación｜vi Vị trí hiện tại｜id Lokasi saya｜th ตำแหน่งปัจจุบัน
- 找路線：en Routes｜ja 路線｜ko 노선｜es Líneas｜vi Tuyến｜id Rute｜th สายรถ
- 找站牌：en Stops｜ja バス停｜ko 정류장｜es Paradas｜vi Trạm｜id Halte｜th ป้ายรถ
- 起訖：en Trip｜ja 乗換案内｜ko 출발·도착｜es Origen–destino｜vi Đi từ–đến｜id Asal–tujuan｜th ต้นทาง-ปลายทาง
- 票價：en Fare｜ja 運賃｜ko 요금｜es Tarifa｜vi Giá vé｜id Tarif｜th ค่าโดยสาร
- 班表：en Timetable｜ja 時刻表｜ko 시간표｜es Horario｜vi Lịch chạy｜id Jadwal｜th ตารางเวลา
- 儲存：en Save｜ja 保存｜ko 저장｜es Guardar｜vi Lưu｜id Simpan｜th บันทึก
- 查看完整動線：en View full route｜ja ルートの詳細を見る｜ko 전체 경로 보기｜es Ver ruta completa｜vi Xem toàn bộ lộ trình｜id Lihat rute lengkap｜th ดูเส้นทางทั้งหมด
- 取得所在位置：en Get my location｜ja 現在地を取得｜ko 현재 위치 가져오기｜es Obtener mi ubicación｜vi Lấy vị trí của tôi｜id Ambil lokasi saya｜th ใช้ตำแหน่งปัจจุบัน
