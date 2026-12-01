# Marketing Summary — পরিকল্পনা ও আলোচনা

**⬅ ফিরে যান:** [Marketing Summary](00_Index.md)

> **অবস্থা (২০২৬-১২-০১):** স্থগিত — ব্যবহারকারী পরে এটা নিয়ে কাজ করবেন; বাকি প্রশ্ন পরে আলোচনা। (২০২৬-১১-৩০: আলোচনা চলছে।) ব্যবহারকারীর নির্দেশ — *"কাজ শুরু করবে না, এটা নিয়ে আরো আলোচনা লাগবে।"* নিচের সিদ্ধান্তগুলো এ পর্যন্ত নেওয়া; শেষে খোলা প্রশ্ন।

## ১. উদ্দেশ্য
- নতুন একটা কোম্পানির (Platform থেকে যোগ হবে) জন্য **Marketing Summary** মডিউল — Order Summary-তে যা যা আছে **ঠিক তেমন ডিজাইন ও ফাংশন**: Excel-এর মতো শিট, Create New, View All (ফিল্টার, Bulk Edit, Copy Row, Re-Order, Delete), Column Setup (Mandatory, ফর্মুলা, রঙের নিয়ম, রোল অনুযায়ী View/Edit), Excel Export/Print, Audit Log, Dashboard, রিপোর্ট, Merchandising Team, Mail Schedule।
- **Platform → Modules:** OPT_IN (`LicensedModules::OPT_IN`) — আপনাআপনি কারো জন্য চালু হবে না; শুধু নতুন কোম্পানিতে চালু। **Norban Group-কে দেওয়া হবে না।**
- কলাম শুধু Excel-এর "Total Order" শিটের গুলো (+ PAC)। Order Summary-র বাকি কলাম লাগলে পরে **Column Setup → Add Column** দিয়ে।

## ২. এ পর্যন্ত সিদ্ধান্ত (২০২৬-১১-৩০)
| বিষয় | সিদ্ধান্ত |
|---|---|
| কোম্পানি | **FilVert Tex Limited (FTL)** — নতুন কোম্পানি, Platform থেকে যোগ হবে (২০২৬-১১-৩০)। |
| PAC | **PAC কলাম যোগ হবে** (Excel-এ নেই; সেখানে Quantity (PCS) = Ticket × 1)। **FTL FOB Value আর PU FOB Value গুণ হবে Ticket দিয়েই** (Excel-এর মতো), PCS দিয়ে নয়। |
| পুরোনো ডেটা | **Import Excel অপশন থাকবে।** "Total Order" শিটের ডেটা পরে ব্যবহারকারী নিজে ইমপোর্ট করবেন। বাকি শিটের (LDD/RFI wise Summary) ডেটা ইমপোর্ট নয় — অর্ডার থেকে রিপোর্ট **আপনাআপনি** হবে। |
| ড্রপডাউনের তালিকা | **Marketing Summary-র নিজের তালিকা** (অন্য মডিউলের তালিকার ওপর নির্ভর নয়)। |
| Buyer মাস্টার | **Marketing Summary-র ভেতরে সহজ একটা Buyer স্ক্রিন** (বায়ার থাকবে কোম্পানির বায়ার-মাস্টার টেবিলেই, যাতে টিম ধরে দেখানো চলে; Merchandise Desk লাগবে না)। |
| টিম | **Merchandising Team আর টিম ধরে বায়ার দেখানো লাগবে** (Order Summary-র মতো: মার্চেন্ডাইজার নিজের বায়ার, টিম হেড টিমের, ডিপার্টমেন্ট হেড ডিপার্টমেন্টের; নিজের বায়ার ছাড়া সেভ আটকানো)। |
| রিপোর্ট | Order Summary-র মতোই: **LDD Pending Summary, RFI Pending Summary, Buyer Month Wise** — সাথে **Yarn Purchase Balance**। **LDD আর RFI Pending Summary পরে করা হবে** (২০২৬-১১-৩০)। |
| নোটিফিকেশন ও মেইল | **লাগবে** — অর্ডার বদলালে টিমকে জানানো (Order Summary-র মতো নোটিফিকেশন + Mail Schedule অনুযায়ী মেইল)। |
| FTL COMM | **পরিবর্তনশীল, ইনপুট ঘর** — প্রতিটা অর্ডারে হাতে লেখা হয় (স্থির হার নয়)। |

## ৩. Excel বিশ্লেষণ (`Marketing-Summary/Marketing-Summary.xlsx`)
- শিট: **Total Order** (হেডার সারি ২, ডেটা সারি ৪ থেকে, সারি ১-এ গ্রুপের নাম আর SUBTOTAL যোগফল), **LDD wise Summary**, **RFI wise Summary** (pivot), **Sheet1** (স্টাইল-রঙ-পিসের ছোট তালিকা)।
- শিরোনাম: *"FILVERT BUYER RUNNING ORDER SUMMARY"*, পাশে UPDATE DATE।
- ডেটা: আসল অর্ডার **৩৪২টা** (বাকি ~৭৫০ সারি ফাঁকা), ছবি **৩৩৮টা**। বায়ার: Nakata, TBH, EQUUS, Morrison (EMA Textile), PPIT, Takisada/Belluna, NERO SPORTS, Natural Design। ফ্যাক্টরি: NCL, HAL।
- JOB No পুরোনো ধরনে (`NCL-25-1024`) — ইমপোর্টে আজকের ধরনে (`25NCL01024`) বদলাবে (`JobNumber::modern`)।

### ৩.১ কলাম (Excel → Marketing Summary)
"OS-এ" = Order Summary-তে একই কলাম আছে (কী একই রাখা যায়); "নতুন" = Order Summary-তে নেই।

| Excel | কলাম | ধরন | ফর্মুলা / তালিকা | OS-এ? |
|---|---|---|---|---|
| A | Excel SL# | সিস্টেম | শুধু Excel-এ `SUBTOTAL(3,…)` (Export-এ থাকবে) | ✓ |
| B | SERIAL NO | সিস্টেম | — | ✓ |
| C | FACTORY | তালিকা | NCL, HAL (JOB No-তে কোড বসে) | ✓ |
| D | BUYER | বায়ার মাস্টার | টিম ধরে দেখানোর জন্য বায়ার মাস্টারেই থাকতে হবে | ✓ |
| E | BRAND | তালিকা | — | ✓ |
| F | DEPT. | তালিকা | — | ✓ |
| G | SEASON / QUARTER | তালিকা | — | ✓ |
| H | ORDER TYPE | তালিকা | Capacity Assignment, Buying File, BLOCK, BLOCK NOS, NOS Ready Goods, Confirmed PO, HOLD, Cancelled, Cancelled +Liability, DEVELOPMENT … (+ Re-Order) | ✓ |
| I | TP RCVD DATE | তারিখ | — | ✓ |
| J | ORDER CONFIRM DATE | তারিখ | — | ✓ |
| K | ACTUAL LEADTIME vs CONFIRM | দিন (ফর্মুলা) | `[PO wise RFI/SD] − [Order Confirm Date]` | ✓ |
| L | ACTUAL PO ISSUE DATE | তারিখ | — | ✓ |
| M | ACT. LEADTIME vs PO | দিন (ফর্মুলা) | `[PO wise RFI/SD] − [Actual PO Issue Date]` | ✓ |
| N | ARTWORK | ছবি | — | ✓ |
| O | ITEM | তালিকা | T-SHIRT, TANK TOP, POLO, POLO RUGBY, SWEAT TOP, SWEAT ZIPPER, PANT, WOVEN SHIRT, WOVEN PANT, SKIRT, BOXER, LONG DRESS, OTHER | ✓ |
| P | STYLE DESCRIPTION | লেখা | — | ✓ |
| Q | FABRIC TYPE | তালিকা | SINGLE JERSEY, FLEECE, TERRY, PIQUE, INTERLOCK, RIB, SCUBA, DESIGN STRUCTURE, WAFFLE, WOVEN, OTHER | ✓ |
| R | GSM | সংখ্যা/তালিকা | — | ✓ |
| S | FABRIC DESCRIPTION | লেখা | — | ✓ |
| T | SMV | সংখ্যা | — | ✓ |
| U | STYLE NUMBER / NAME | লেখা | — | ✓ |
| V | JOB NO | JOB No | কোম্পানির ধরন 26NCL00001 | ✓ |
| W | UPDATE | সিস্টেম | Last Update Date | ✓ |
| X | COMMERCIAL CONTRACT / LC NUMBER & DATE | তালিকা-লেখা | — | ✓ |
| Y | PO NUMBER | তালিকা-লেখা | — | ✓ |
| Z | COLORS | রঙ + পরিমাণ | — | ✓ |
| AA | QUANTITY (TICKET) (PACK) | সংখ্যা | — | ✓ |
| **নতুন** | **PAC** | সংখ্যা | (সিদ্ধান্ত: যোগ হবে) | ✓ |
| AB | QUANTITY (PCS) | ফর্মুলা | `[Quantity (Ticket)] × [PAC]` (Excel-এ × 1) | ✓ |
| AC | PO wise LDD / ETD | তারিখ | — | ✓ |
| AD | PO wise RFI / SD | ফর্মুলা | `[PO wise LDD/ETD] − 10 দিন` (Order Summary-র থেকে আলাদা) | ✓ |
| AE | DAYS LEFT IN HAND | ফর্মুলা | `[PO wise RFI/SD] − TODAY()` | ✓ |
| AF | SHIPMENT MODE | তালিকা | FOB SEA, FOB AIR, CIF AIR, CPT SEA, FOB SEA-AIR, CIF SEA-AIR, FOB ECO AIR, CIF ECO AIR, UNKNOWN | ✓ |
| AG | FTL FOB | টাকা | — | নতুন |
| AH | FTL COMM | শতাংশ/সংখ্যা | প্রতিটা অর্ডারে আলাদা (Excel-এ 0.09) | নতুন |
| AI | FTL FOB VALUE | ফর্মুলা | `[FTL FOB] × [Quantity (Ticket)]` | নতুন |
| AJ | PU FOB | ফর্মুলা | `[FTL FOB] − [FTL FOB] × [FTL COMM]` | নতুন |
| AK | PU FOB VALUE | ফর্মুলা | `[PU FOB] × [Quantity (Ticket)]` | নতুন |
| AL | PAYMENT TERM | তালিকা/লেখা | যেমন TT AT SIGHT | নতুন |
| AM | PRICE STATUS | তালিকা | CONFIRMED, NOT CONFIRMED, OFFER PENDING | ✓ |
| AN | REMARKS SHORT UPDATE | লেখা | — | নতুন |
| AO | YARN COUNT & YARN COMPOSITION & YARN PRICE | লেখা | — | ✓ (প্রায়) |
| AP | YARN / FABRIC STATUS | তালিকা | BOOKING PENDING, BOOKING DONE, PARTIAL INHOUSE, FULL INHOUSE | নতুন (OS-এ সুতা/ফেব্রিক আলাদা) |
| AQ | 1ST PROTO STATUS | তালিকা | NOT Submitted, COMMENTS PENDING, APPROVED, REJECTED, RESUBMITTED | ✓ |
| AR | TESTING STATUS | তালিকা | একই তালিকা | ✓ (Test Sample Status) |
| AS | FFP STATUS | তালিকা | একই তালিকা | ✓ |
| AT | FFP DATE | তারিখ | — | ✓ |
| AU | TRIMS STATUS | তালিকা | Trims Detail Pending from Buyer, PENDING Trims Booking, Trims Booking DONE, Sewing Trims Inhouse, ALL Trims Inhouse, Other Alert | ✓ |
| AV | FABRIC STATUS | তালিকা | Fabric Booking PENDING, Fabric Booking DONE, Knitting Running, Dyeing Running, Fabric Delivery Running, Fabric Delivery Done … | ✓ |
| AW | PCD | তারিখ | — | ✓ |
| AX | GARMENT PRODUCTION STATUS | তালিকা | Not Started, Cutting Running, Print/Embr Running, Sewing Running, Sewing Complete, Sewing ShortFALL, Other Alert!! | ✓ |
| AY | RFI PLAN DATE | তারিখ | — | ✓ |
| AZ | RFI DIFF. in PLAN | ফর্মুলা | `[PO wise RFI/SD] − [RFI Plan Date]` | ✓ |
| BA | RETAIL PRICE | টাকা | — | ✓ |
| BB | SHIPOUT DATE | তারিখ | — | ✓ |
| BC | SHIPOUT CONDITION | তালিকা | On Time, On Time: RFI Delay, Delay- Accepted, Delay- Air Prepaid, Delay- Sea/Air Prepaid, Delay- Discount, Delay- Cancelled | ✓ |
| BD | SHIPOUT QUANTITY (TICKET) | সংখ্যা | — | ✓ |
| BE | SHIPOUT QUANTITY PCS | সংখ্যা | (PAC যোগ হলে ফর্মুলা হবে কিনা — খোলা প্রশ্ন) | ✓ |
| BF | REASON OF DISCOUNT / PENALTY | লেখা | — | ✓ |
| BG | SHIPMENT STATUS | তালিকা | Ship Out, Shipment Pending | ✓ |
| BH | PAYMENT RCVD DATE | তারিখ | — | ✓ |
| BI | PAYMENT RCVD STATUS | তালিকা | Payment Pending, Payment Received, Payment Partial Rcv | ✓ |
| BJ | FTL MERCHANDISER | তালিকা | — | ✓ (Marketing Merchandiser) |
| BK | PRODUCTION MERCHANDISER | তালিকা | — | ✓ |
| BL | BUYER MERCHANDISER | লেখা | — | ✓ |
| BM | REMARKS | লেখা | — | ✓ |

যোগফল (সারি ১-এর SUBTOTAL): Quantity (Ticket), Quantity (PCS), FTL FOB Value, PU FOB Value, Shipout Qty (Ticket), Shipout Qty (PCS)।

### ৩.২ রিপোর্ট শিট আর Yarn Purchase Balance
- দুটো রিপোর্ট শিটে **৮টা করে pivot** (একটা LDD, আরেকটা RFI তারিখ ধরে), প্রতিটা বায়ার × মাস, ফিল্টার Shipment Pending আর Order Type:
  1. **Buyer + Dept** — Order Qty, Number of Style, Order Value, Yarn Purchase Balance Value
  2. **Buyer + Item** — একই মানগুলো
  3. **Buyer × Order Type (Confirm + Block)** — পরিমাণ
  4. **Base Hanger / Fabric** জমা ও অনুমোদন — স্ট্যাটাস ধরে স্টাইল সংখ্যা
  5. **Black Seal / Fit Sample** জমা ও অনুমোদন
  6. **FFP / GSS Sample** জমা ও অনুমোদন
  7. **Fabric Booking Pending** — Fabric Status ধরে
  8. **Trims Booking Pending** — Trims Status ধরে
- Order Summary-র **Buyer Month Wise** এখন শুধু ১ নম্বরের মতো (বায়ার → Dept → মাস; Qty, Style, Value) — Yarn Purchase Balance Value যোগ করতে হবে; ২–৮ সেখানে নেই।
- ৪–৬ নম্বরের কলাম (Base Hanger Status, Black SS/Fit Status, FFP/GSS Status) এখনকার "Total Order" শিটে নেই (সেখানে 1ST PROTO, TESTING, FFP STATUS) — এগুলোও পুরোনো চওড়া শিটের।
- **LDD wise Summary / RFI wise Summary (১ নম্বর)** = বায়ার + Dept × মাস (LDD বা RFI ধরে): Order Qty, Number of Style, Order Value, **Yarn Purchase Balance**; ফিল্টার Shipment Pending আর Order Type। Order Summary-র **Buyer Month Wise**-এর সাথে মেলে (সেখানে LDD/RFI বাছাই আছে) — সারিতে Dept আর Yarn Purchase Balance যোগ করতে হবে।
- **খেয়াল:** pivot-গুলোর উৎস এই শিটেরই **পুরোনো, আরও চওড়া সংস্করণ** (১৪০টা কলাম, `D2:BM251`) — সেখানে ছিল *Total Yarn Requirement (KG), Yarn Purchased Quantity (KG), Yarn Purchase Balance (KG), Avg Yarn Price/KG, Yarn Value as per Requirement, Yarn Purchase Balance Value*। এখনকার সেভ করা "Total Order" শিটে (২০২৬-১১-৩০ ১৩:১৯) এই কলামগুলো **নেই** — ব্যবহারকারী বলেছেন hide/filter ছিল, unhide করেছেন (sheet password `norvert`); ফাইলটা তখনো Excel-এ খোলা ছিল, তাই হয়তো সেভ হয়নি। Order Summary-তে এগুলোর ফর্মুলা আছে (10. Yarn Status গ্রুপ): Cutting Req Qty, Total Yarn Requirement = consumption × qty …, Yarn Purchase Balance = Requirement − Purchased।

## ৪. যা সহজ (আগে থেকে আছে)
- **শিটের কোড আবার ব্যবহার:** Order Summary-র শিট (সামনের `OrderSheet`, Column Setup, Mandatory, ফর্মুলা ইঞ্জিন, Bulk Edit, Copy/Re-Order, ফিল্টার, Print) আগেই Dev Sample, Export Statement আর Pre-Budget রিকুইজিশনে নিজের টেবিলসহ আবার ব্যবহার হয়েছে — Marketing Summary একই ধাঁচে (নিজের টেবিল: যেমন `ms_orders`, `ms_columns`, `ms_groups`, `ms_changes`, `ms_column_events`; নিজের মডিউল ফোল্ডার, lang, টেস্ট — "নতুন মডিউল নিজের টেবিলে" নিয়ম)।
- **Excel Export:** কোম্পানির নিজের Excel টেমপ্লেটে লেখা হয় (`ExcelExport`, টেমপ্লেট থেকে শিরোনাম, SUBTOTAL, ফর্মুলা, ছবি) — এই ফাইল থেকে টেমপ্লেট কেটে নিলে Export হুবহু এর মতো।
- **Excel Import:** Order Summary-র ইমপোর্টার হেডার মিলিয়ে পড়ে, ছবিও তোলে, আর তালিকায় নতুন মান যোগ করতে পারে (`ExcelImport`, `ListFiller`) — Marketing Summary-তে স্ক্রিনে **Import Excel** বোতাম (Export Statement-এ যেমন আছে)।
- **Platform লাইসেন্স:** `LicensedModules::OPT_IN`-এ যোগ করলেই বাকিটা (Modules ট্যাব, মেনু লুকানো) আগের মতো।

## ৫. বাধা ও প্রস্তাবিত সমাধান
1. **মাস্টার ডাটা।** Order Summary-র ড্রপডাউন আসে তিন জায়গা থেকে — কোম্পানির মাস্টার (Factory, Buyer, Supplier, Colour), Lookup তালিকা (Brand, Season, Dept, প্রায় ৩০টা স্ট্যাটাস) আর Pre-Budget-এর তালিকা (Order Type, Item, Fabric Type …)। নতুন কোম্পানির সব খালি; Pre-Budget না থাকলে সেই তালিকার স্ক্রিনই পাবে না; Excel-এর মানও আলাদা।
   **সমাধান (সিদ্ধান্ত):** Marketing Summary-র **নিজের তালিকা** + নিজের **Lists** স্ক্রিন; শুরুর মান Excel-এর ড্রপডাউন থেকে; ইমপোর্টে নতুন মান তালিকায় যোগ।
2. **Buyer মাস্টার।** টিম ধরে দেখানোর জন্য বায়ার বায়ার-মাস্টারেই থাকতে হবে, কিন্তু Buyer master স্ক্রিন **Merchandise Desk**-এ (Buyer Office, Country-ও লাগে) — নতুন কোম্পানির শুধু Marketing Summary থাকলে স্ক্রিনটা পাবে না। **খোলা প্রশ্ন** (নিচে)। Factory মাস্টার Settings-এ (সব কোম্পানি পায়) — সমস্যা নেই।
3. **Merchandising Team।** Order Summary-র টিম স্ক্রিন Order Summary-র ভেতরে। **প্রস্তাব:** Marketing Summary-র নিজের Team স্ক্রিন; ডেটা একই টিম টেবিলে কোম্পানি ধরে (কোনো কোম্পানির দুটো মডিউলই থাকলে আলাদা রাখতে আলাদা `kind`)।
4. **Order Summary-র অন্য যোগসূত্র।** Pre-Budget রিকুইজিশনের লিংক, Budget Status কলাম, বাজেট বাতিলের নিয়ম (Rebudget) — Marketing Summary-তে লাগবে না বলে ধরা (খোলা প্রশ্ন)। JOB No-র সিরিয়াল কোম্পানি ধরে আলাদা — `JobNumber::SOURCES`-এ Marketing Summary-র টেবিল যোগ।
5. **LDD / RFI Pending Summary।** Order Summary-তে "কী বাকি" ঠিক হয় নির্দিষ্ট স্ট্যাটাস কলামের মান থেকে (`OrderPending`) — Marketing Summary-র তালিকার মান আলাদা (যেমন Fabric Status-এ "Knitting Running"), তাই **কোন মান মানে "বাকি"** তা নতুন করে ঠিক করতে হবে।
6. **Yarn Purchase Balance।** এখনকার শিটে উৎস-কলাম নেই (৩.২) — কলামগুলো যোগ করতে হবে, ফর্মুলা ঠিক করতে হবে।
7. **নোটিফিকেশন ও মেইল।** Order Summary-র এডিট নোটিস, Mail Schedule আর দৈনিক মেইলের মতো — নিজের Mail Schedule স্ক্রিন।
8. **রুটিন:** নতুন পারমিশন (view, view_all, create, update, delete, print, export, column setup, team, mail), মেনু (MenuRegistry), রোলে পারমিশন (Merchandiser/Head), বাংলা-ইংরেজি lang, টেস্ট; সার্ভারে Permission/Role seeder + `access:sync-menus`।
9. **ইমপোর্ট:** ফাঁকা সারি (~৭৫০) বাদ; কিছু ছবি WMF ফরম্যাটে (পড়া যায় না) — সেগুলো বাদ পড়বে।

## ৬. খোলা প্রশ্ন (পরের আলোচনায়)
**উত্তর পাওয়া গেছে (২০২৬-১১-৩০):** কোম্পানি FilVert Tex Limited (FTL); Buyer স্ক্রিন Marketing Summary-র ভেতরে; LDD/RFI Pending Summary পরে; FOB Value Ticket দিয়ে গুণ; FTL COMM ইনপুট।

বাকি:
1. ~~কোম্পানি কোড~~ — **`FTL`** (২০২৬-১২-০১)। কোম্পানির ফ্যাক্টরি কি NCL ও HAL-ই (JOB No-তে এই কোড বসবে, যেমন 26NCL00001)?
2. **Yarn Purchase Balance Value:** উৎস-কলামগুলো এখনকার শিটে নেই — Total Yarn Requirement (KG), Yarn Purchased Qty (KG), Avg Yarn Price/KG, Yarn Value as per Requirement … কোনগুলো কলাম হিসেবে থাকবে আর ফর্মুলা কী? (unhide করা কলামসহ ফাইলটা সেভ করে আবার দিলে মিলিয়ে নেওয়া যাবে।)
3. **Buyer Month Wise-এ কোন pivot-গুলো লাগবে** — শুধু ১ নম্বর (Buyer + Dept), নাকি ২ (Buyer + Item) আর ৩ (Confirm + Block)-ও? ৪–৮ (স্যাম্পল আর বুকিং) কি LDD/RFI Pending Summary-র সাথে পরে?
4. **Shipout Quantity PCS:** হাতে লেখা থাকবে নাকি `Shipout Qty (Ticket) × PAC`?
5. FTL COMM স্ক্রিনে % (9%) দেখাব নাকি দশমিক (0.09)? (ইনপুট — সিদ্ধান্ত হয়েছে; দেখানোর ধরন বাকি।)
6. **"FTL" / "PU"** — কলামের নাম এভাবেই থাকবে (Column Setup থেকে পরে বদলানো যায়)?
7. **Re-Order বোতাম** থাকবে কি (এখানে বাজেট নেই, তাই শুধু অর্ডার কপি — নতুন JOB No)?
8. **Dashboard:** Order Summary-র ড্যাশবোর্ডের মতো একই কার্ড, নাকি আলাদা?
9. **Sheet1** (স্টাইল-রঙ-পিসের তালিকা) — কী কাজে লাগে, মডিউলে লাগবে কি?
10. **Buyer স্ক্রিনে কী কী ঘর** — নাম, শর্ট নেম, কোড যথেষ্ট, নাকি দেশ/ঠিকানাও?
11. Pre-Budget বা অন্য মডিউলের সাথে যোগ লাগবে কি (ধরে নিয়েছি — না)? মোবাইল অ্যাপে লাগবে কি?
