# Post-Budget — পরিকল্পনা

**⬅ ফিরে যান:** [Post-Budget](00_Index.md)

> **অবস্থা (২০২৬-১২-০৭):** ধাপ ১ থেকে ৪ তৈরি আর পরীক্ষা করা হয়েছে (অংশ ১২)। পরের ধাপগুলোর পরিকল্পনা আবার করা হয়েছে (অংশ ১৩): ধাপ ৫ হলো Pre vs Post vs Issued তুলনা, ধাপ ৬ হলো Pre-Budget রিভাইজ হলে Post-Budget রিভাইজ। প্রতিটা ধাপ শুরু হবে ব্যবহারকারীর OK পাওয়ার পরে।
> **উৎস:** Norban এর `SUMMARY JOB SHEET.xlsx` ("STATEMENT OF BUDGET SHEET", ২০৭টা সারি) আর তার সাথে link করা কন্ট্রাক্ট ধরে cost ফাইলগুলো (`JOB_SHEET_21_NOV_2026/NORBAN COMTEX COST SHEET/<buyer>/`)।

## ১. লক্ষ্য

**কন্ট্রাক্ট নম্বর ধরে** এক জায়গায় দেখা যাবে:
- বাজেট কত, আর কিসে কিসে
- কোন আইটেম কবে ইস্যু হয়েছে, কে ইস্যু করেছে
- বাজেটের কোন কোন আইটেম ইস্যু হতে বাকি আছে

এখন এই কাজ Excel এ হয়। এন্ট্রিতে অনেক সময় লাগে, আর গত রিভিউতে ভাঙা link, ভুল সেল, একই জব দুবার, এসব ভুল পাওয়া গেছে।

## ২. সিদ্ধান্ত (২০২৬-১২-০২ থেকে ০৬)

| বিষয় | সিদ্ধান্ত |
|---|---|
| Pre আর Post | **আলাদা।** Post-Budget এর নিজের টেবিল, নিজের এন্ট্রি। Pre-Budget থেকে কোনো সংখ্যা আসবে না। পরের ধাপে Pre আর Post এর তুলনা রিপোর্ট হবে। |
| বাজেট কিভাবে আসবে | Post-budget ঠিক হওয়ার পরে **Merchandiser বাজেট ফাইল import করবে**: Accessories এর অংশ Excel থেকে import হবে, বাকি খাত হাতে লিখবে। **Save করলেই এটাই Post-Budget।** কোনো অনুমোদন লাগবে না, সাথে সাথে ইস্যু করা যাবে। |
| হিসাবের মুদ্রা | **সব হিসাব ডলারে।** বাজেট, ইস্যু আর বাকি সব USD তে। Accessories এর qty / unit / rate Excel থেকে তথ্য হিসেবে আসবে, তবে বাকির হিসাব হবে ডলারে। |
| যে খাতগুলোর ইস্যু হয় | **Yarn, Woven Fabric, AOP, Embellishment, Accessories (Trims), Knitting, Dyeing, CM**। সবগুলোর ইস্যু হয়। |
| ইস্যুর একক | **জব ধরে।** Accessories এর ক্ষেত্রে জবের ভেতরে **Accessories আইটেম ধরে**। |
| ইস্যুর ধাপ | **সরাসরি ইস্যু।** আগে কোনো Requisition বা অনুমোদন লাগবে না। |
| কে কী করবে | বাজেট দেবে **Merchandiser**, ইস্যু করবে **Commercial / Store** |
| বাজেটের বেশি ইস্যু | **আটকানো হবে না** (২০২৬-১২-০৬ বদল: আংশিক ইস্যু হয়, আর কিছু জায়গায় বাজেটের বেশিও ইস্যু করতে হয়)। ইস্যু করার সময় সতর্কবার্তা দেবে, আর রিপোর্টে লাল চিহ্ন থাকবে। |
| MATCHED | **CM ETC. Merchandiser নিজে লিখবে** (Excel এর মতো)। MATCHED = সব খাতের যোগ (Accessories আর CM ETC. সহ) ÷ Value, প্রতিটা জবে আর বাজেটের মোটে। ১০০% না হলে (১ ডলারের কম পার্থক্য rounding ধরা হয়) Save আটকাবে না: সতর্কবার্তা দেবে, আর বাজেট পাতায় ও Budget List এ লাল চিহ্ন থাকবে। আগের হিসাব করা "Other Utilities" বাদ গেছে। |
| Contract Order Summary তে না থাকলে | **হাতে Contract আর Job লেখা যাবে** |
| টেবিলের চেহারা | **Order Summary এর মতো শিট:** Column Setup (কলাম আর ফর্মুলা বদলানো যায়), হেডার ফিল্টার, টোটাল সারি, রঙের নিয়ম, Bulk Edit, Excel export |
| সাইডবার | **"PRE BUDGET" সেকশনের নাম বদলে "BUDGET"।** তার ভেতরে Pre-Budget, Post-Budget আর Master Data। |
| Platform | **Pre-Budget এর মতো সব কোম্পানির জন্য চালু।** লাইসেন্সের সাধারণ মডিউল, OPT_IN না। |
| কলামের নাম | Pre-Budget এর Budget Report এর নামের সাথে মিলিয়ে (অংশ ৯) |

## ৩. Excel এ এখন কী আছে (যা থেকে নকশা বানানো)

একেকটা কন্ট্রাক্টের cost ফাইলে চারটা অংশ থাকে। উদাহরণ: `TBH GLOBAL/NCL-TBH -028-AUG-26.xlsx`

| শিট | কী থাকে |
|---|---|
| **YARN REGISTER** | কন্ট্রাক্টের yarn বাজেট (স্টক থেকে কত kg, কিনতে হবে কত kg), তারপর তারিখ ধরে ইস্যু (SL, kg, USD)। শেষে Balance। |
| **AOP & EMBLISHMENT REGISTER** | বাজেটের অঙ্ক, তারপর প্রতিটা ইস্যু (Vendor, PI No, তারিখ, অঙ্ক)। শেষে Total Issued আর Balance। |
| **লট শিট** (নাম qty দিয়ে: `52000`, `57000`…) | **এখান থেকেই Accessories import হবে।** লটের Job গুলো, Style, Order Qty। প্রতিটা Job এর নিচে আইটেমের সারি। তারপর PI নম্বর ধরে কলামে ইস্যুর মান, Total USD, Diff। |
| **SUMMARY** | প্রতিটা SL (লট) এ Budget Qty, FOB, Trim Budget, Trim Issued, Balance আর Job এর তালিকা |

`SUMMARY JOB SHEET` এর **একেকটা সারি = কন্ট্রাক্টের একেকটা বাজেট লট (SL)**।

### Accessories শিটের গঠন (২২টা ফাইলের ১০০টা শিট মিলিয়ে দেখা)

- হেডার সবসময় **৪ নম্বর সারিতে** (একটা ফাইলে ৫ এ)। হেডারের ধরন **৪৬ রকম**, তবে কলামগুলো একই; শুধু নাম আর ক্রম আলাদা।
- **Job, Style, Order Qty, FOB** থাকে শুধু প্রতিটা জবের প্রথম সারিতে। তার নিচের সারিগুলো একই জবের আইটেম। প্রতিটা জবের ব্লক শেষ হয় **"Total Qty"** সারি দিয়ে। শিটের শেষে "Grand Total" বা "TOTAL"।
- একই কলামের ভিন্ন ভিন্ন নাম (import এর সময় এগুলো একই কলাম ধরা হবে):

| কলাম | Excel এ যত নামে পাওয়া গেছে |
|---|---|
| Job No | Job List, Job |
| Style | Style no., Style No and PO, Style |
| Order Qty | Order Quantity, Order Qty |
| Excess % সহ Qty | Order qty with (+3 %), Order Qty (+5%) … (শতাংশ নামের ভেতরে লেখা) |
| FOB Price / Value | Price, FOB Price / Value, FOB Value |
| ধরন | Acessories Item, Trims Items |
| আইটেম | Acc. Name, Acc.Name |
| Supplier | Supplier |
| Nominated কিনা | Buyer Nominated/ Non Nominated (বানানের ভুলসহ "niminated") |
| Cost/pc, Cost/dz | Cost per pc Garment, Cost/pc Garments; Cost per DOZ Garments, Cost/dz Garments |
| Rate, Unit | Rate for Accessories item, Rate for Accessories, Unit Price/pc, Price per Dz; Unit |
| বাজেটের মান | Total Value (না থাকলে হিসাব হবে Cost/dz × Qty ÷ 12 থেকে) |
| আগে হওয়া ইস্যু | PI নম্বর লেখা কলামগুলো (NCL-26087, MTO… ), Total Purchase / TOTAL USD. |

## ৪. মূল ধারণা

```
Contract (Order Summary এর "Commercial Contract Number", না থাকলে হাতে লেখা)
 └─ Budget (একবারে দেওয়া এক লট = Statement এর এক সারি; নম্বর PSB-…; Revise হলে R1)
     └─ Job (Order Summary এর Job No, না থাকলে হাতে লেখা; Style / Qty / FOB সহ)
         └─ Budget Line: খাত + (Accessories হলে আইটেম) + USD
              └─ Issue (অনেকগুলো): তারিখ, কে, Supplier/Vendor, PI/WO No, USD
```

**বাকি (USD) = বাজেট − ইস্যু।** হিসাব হবে লাইন ধরে (জব × খাত/আইটেম), আর সেখান থেকে জব, লট, কন্ট্রাক্ট পর্যন্ত যোগ হবে।

| খাত | বাজেট লাইন | কিভাবে আসবে | ইস্যুতে কী থাকবে |
|---|---|---|---|
| Accessories | প্রতি জবে প্রতি আইটেম: আইটেম, Supplier, Nominated, Unit, Qty (excess সহ), Rate, Cost/pc, Cost/dz, **USD** | **Excel import** (বদলানো যাবে) | Supplier, PI No, **USD** |
| Yarn, Woven Fabric, AOP, Embellishment, Knitting, Dyeing, CM | প্রতি জবে প্রতি খাত: **USD** (চাইলে নোট: kg / yds) | **হাতে লেখা** | Supplier / Vendor / Factory, PI/WO No, **USD** |

## ৫. ওয়ার্কফ্লো

```
Merchandiser                               Commercial / Store                  Management
────────────                               ──────────────────                  ──────────
১. Contract বাছে (বা লেখে) → Job আসে
২. Accessories শিট Import → মিলিয়ে দেখে
৩. বাকি খাতের USD জব ধরে লেখে
৪. Save → PSB-0001, সাথে সাথে ইস্যুযোগ্য  ──▶  ৫. Issue: Contract → আইটেম → Job → USD
                                                (বাকির বেশি দেওয়া যাবে না)
৬. দরকার হলে Revise R1                   ◀──  বাকি আপডেট হয়                    ৭. Statement / Contract
   (ইস্যু হয়ে যাওয়া অঙ্কের নিচে                                                  Ledger, Excel, প্রিন্ট
    বাজেট নামানো যাবে না)
```

## ৬. স্ক্রিন

### ৬.১ বাজেট (Merchandiser)

1. **অনুমোদিত (APPROVED) Pre-Budget বাছলেই** (২০২৬-১২-০৭ থেকে) তার Contract, Buyer, Style / Job, Qty, Value আর খাতের USD চলে আসবে। সব বদলানো যাবে, Style যোগ বা বাদ দেওয়া যাবে। একটা Pre-Budget থেকে একটাই Post-Budget। Pre-Budget ছাড়া হাতে লেখার অপশনও আছে। (আগে Contract বাছলে Order Summary থেকে Job আসত।)
2. **Accessories Import**, তিন ধাপে:
   - ফাইল দিলে প্রতিটা শিটের নাম আর তাতে কয়টা জব আছে দেখাবে। কোন শিট নেবে, বেছে নেবে (Excel এ একটা লটের শিট = একটা বাজেট)।
   - নাম দিয়ে কলাম মেলানো হবে (অংশ ৩ এর তালিকা)। মেলাতে না পারলে ইউজার নিজে কলাম বেছে দেবে, আর সেই বাছাই পরের বারের জন্য মনে রাখা হবে।
   - **আগে দেখা (preview):**
     - জব ধরে আইটেম আর USD, আর ফাইলের Grand Total এর সাথে মিলছে কিনা।
     - শিটের Job No আর বাজেটে বাছা Job মিলছে কিনা।
     - নতুন আইটেম বা Supplier, যা master এ নেই (একবারে যোগ করে দেওয়া যাবে)।
     - সব ঠিক থাকলে Import।
3. **বাকি খাত (Yarn, Woven, AOP, Emb, Knitting, Dyeing, CM):** জব হবে সারি, খাত হবে কলাম, একটা ছোট গ্রিডে USD লিখবে। Excel থেকে paste করা যাবে, ঘরে `221713+37525` লেখা যাবে।
4. **নিচে সাথে সাথে মোট দেখাবে:** খাত ধরে USD, Value এর %, CM + Others, MATCHED।
5. **Save।** তখনই বাজেট নম্বর দেওয়া হবে, আর বাজেট ইস্যুর জন্য খুলে যাবে। Draft নিজে সেভ হবে। কে কী বদলেছে Audit Log এ থাকবে (Excel এর `*0+` এর বদলে)।

### ৬.২ ইস্যু (Commercial / Store), এক পাতায়

```
① Contract No [NCL/TBH/028/AUG/26 ▼]
   খাত ধরে কার্ড: বাজেট · ইস্যু · বাকি (USD)

② আইটেম [Care Label ▼]     ← শুধু যেগুলোর বাকি আছে; পাশে মোট বাকি
   (খাত বেছে নিলে তালিকা ছোট হয়: Yarn / Woven / AOP / Emb / Knit / Dye / CM / Accessories)

③ এই আইটেম যে Job গুলোতে আছে:
   ☑ 26NCL00299  LATS0121-009  বাজেট $309.00  ইস্যু $0  বাকি $309.00  → ইস্যু [$309.00]
   ☑ 26NCL00298  LATS0213-014  বাজেট $226.60  ইস্যু $0  বাকি $226.60  → ইস্যু [$226.60]

④ Supplier [Montrims] (বাজেট থেকে ভরা) · PI/WO No [ ] · তারিখ [আজ]   [Issue]
```

- টিক দিলে বাকিটা নিজে বসে যাবে, কমানো যাবে।
- **বাকির বেশি দিলে Save হবে না।** সার্ভার আবার যাচাই করবে, একসাথে দুজন ইস্যু করলেও।
- এক PI তে কয়েকটা জব একবারে।
- ইস্যু বাতিল (ভুল এন্ট্রি) করা যাবে কারণ লিখে। বাতিল হলে বাকি ফিরে আসবে, ইতিহাস থেকে যাবে।

### ৬.৩ শিট আর রিপোর্ট (Order Summary এর মতো)

| স্ক্রিন | কী দেখায় |
|---|---|
| **Statement of Budget** (মূল শিট) | প্রতি বাজেটে এক সারি। Contract, Buyer, Date, Qty, Value, খাত ধরে বাজেট, % of Value, MATCHED, Accessories বাজেট বনাম ইস্যু, +/-, Job No। Column Setup দিয়ে কলাম আর ফর্মুলা বদলানো যাবে। হেডার ফিল্টার, টোটাল সারি, রঙের নিয়ম (যেমন বাকি নেগেটিভ হলে লাল), Excel export (ওদের লেআউটে), প্রিন্ট। সারিতে ক্লিক করলে বাজেট খুলবে। |
| **Contract Ledger** | এক কন্ট্রাক্টের খাত, আইটেম আর জব ধরে বাজেট / ইস্যু / বাকি। প্রতিটা ইস্যুর তারিখ, কে, PI/WO। Yarn Register আর AOP & Emb Register এর বদলে এটা। |
| **Issue Log** (শিট) | সব ইস্যু: তারিখ, Contract, Job, খাত/আইটেম, Supplier, PI, USD, কে। হেডার ফিল্টার, Excel। |
| **Pending Issue** | যেসব কন্ট্রাক্ট বা আইটেমের বাকি আছে, খাত, Supplier আর বায়ার ধরে |
| *(পরের ধাপ)* **Pre vs Post** | Job / Contract / Buyer ধরে প্রতিটা খাতে Pre \| Post \| পার্থক্য \| % |

## ৭. নিয়ম আর ভুল আটকানো

- একটা Job একসাথে একটাই চালু বাজেটে থাকতে পারবে। ফলে একই জব দুবার আসবে না।
- কোনো লাইনে ইস্যু থাকলে সেই লাইন মোছা যাবে না, আর বাজেট ইস্যুর নিচে নামানো যাবে না।
- Buyer, Contract, Job আসবে Order Summary থেকে (না থাকলে হাতে লেখা, তবে Buyer আসবে master থেকে)। Supplier আসবে Supplier Master থেকে, Unit আসবে UOM master থেকে।
- Import এর মোট ফাইলের Grand Total এর সাথে না মিললে Save এর আগে সতর্কবার্তা দেবে।
- দেখার অধিকার: Merchandiser দেখবে নিজের team এর বায়ার (`OrderScope`)। Commercial / Store / Management দেখবে সব (`postbudget.view_all`)।
- পারমিশন: `postbudget.view`, `postbudget.budget` (Merchandiser), `postbudget.issue` (Commercial/Store), `postbudget.issue_cancel`, `postbudget.view_all`, `postbudget.columns` (Column Setup)।

## ৮. টেবিল (প্রস্তাব, মডিউল `app/Modules/PostBudget`)

| টেবিল | কী রাখে |
|---|---|
| `psb_groups` / `psb_columns` / `psb_column_events` | Statement শিটের Column Setup (Order Summary এর মতো; snapshot JSON এ) |
| `psb_budgets` | company, budget_no (PSB-…), revision_no, parent_id, contract_no, buyer_id, date, status (OPEN / REVISED / CLOSED), values jsonb (Statement এর হাতে লেখা কলাম, যেমন Remarks), created_by… |
| `psb_budget_jobs` | budget → os_order_id (nullable), job_no, style, qty, fob_value |
| `psb_budget_lines` | budget_job, head (YARN / WOVEN / AOP / EMB / KNIT / DYE / CM / ACC), accessory_item_id (ACC হলে), supplier_id, usd, info jsonb (unit, qty, rate, cost/pc, cost/dz, nominated, excess %, kg/yds নোট) |
| `psb_issues` | company, issue_no, contract_no, date, supplier_id, ref_no (PI/WO), issued_by, cancelled_at/by/reason |
| `psb_issue_lines` | issue → budget_line, usd |
| `psb_import_maps` | কোম্পানির মনে রাখা কলাম-মেলানো (Excel এর নাম → কলাম) |
| `psb_changes` | Audit Log |

- বাকি হিসাব হবে `lines.usd − SUM(issue_lines.usd, বাতিল বাদে)` থেকে। যাচাইয়ের সময় budget line এ লক থাকবে (`FOR UPDATE`)।
- Master একই থাকবে: Accessories আইটেম (`pb_accessory_items`), Supplier Master, UOM। ফলে Pre আর Post এর তুলনা আইটেম ধরে মিলবে।

## ৯. কলামের নাম (Excel → সিস্টেম)

| Excel | সিস্টেম |
|---|---|
| QTY. / VALUE USD | Qty (pcs) / Value ($) |
| YARN KGS. / YARN PURCH $ | Yarn (kg) / Yarn Purchase ($) |
| FABRIC PUR $ / EMBLISH $ / AOP | Woven Purchase ($) / Embellishment Purchase ($) / AOP ($) |
| COST → YARN, KNITTING, DYEING, FABRIC & FRIGHT, ACCESS., EMBLISH, CM ETC. | Yarn Value ($), Knitting, Dyeing, Woven Value ($), Accessories, Embellishment, CM (শুধু CM, Other Utilities নয়) |
| % OF COST এর কলামগুলো, TOTAL COST, MATCHED | একই নাম + %, Total Cost %, Total % |
| REQ. ACCESS. COST / ACCESS. COST (+/-) | Accessories Issued ($) / Accessories Balance ($) |
| Style Number (৫০+ কলাম) | Job No (এক কলামে তালিকা) |

## ১০. কাজের ধাপ

| ধাপ | কাজ |
|---|---|
| ১ | মডিউল, টেবিল, পারমিশন। সাইডবারে "BUDGET" সেকশন। বাজেট স্ক্রিন: Contract → Job, বাকি খাতের গ্রিড, Save, Audit Log। |
| ২ | Accessories Import: শিট বাছা, নাম দিয়ে কলাম মেলানো আর মনে রাখা, PI কলাম থেকে আগের ইস্যু, preview, Grand Total / Total Purchase মেলানো, নতুন আইটেম/Supplier |
| ৩ | ইস্যু স্ক্রিন (Contract → আইটেম → Job → USD, বেশি হলে আটকানো, বাতিল) আর Issue Log |
| ৪ | Statement শিট (Order Summary এর মতো, Column Setup, Excel export / প্রিন্ট), Contract Ledger, Pending Issue, ড্যাশবোর্ড কার্ড |
| ৫ | **Pre vs Post vs Issued** তুলনা (অংশ ১৩.১) |
| ৬ | **Pre-Budget রিভাইজ হলে Post-Budget রিভাইজ** (অংশ ১৩.২) |
| ৭ | অনুমোদিত Pre-Budget যেগুলোর Post-Budget হয়নি তাদের তালিকা আর নোটিশ; বাজেট Close / Reopen (অংশ ১৩.৩) |
| ৮ | Statement এর ২০৭টা Legacy সারি (অংশ ১১): **পরে সিদ্ধান্ত হবে** |

প্রতিটা ধাপের শেষে টেস্ট লেখা হবে, ব্রাউজারে নিজে চালিয়ে দেখা হবে, আর তৈরি করা নমুনা ডেটা রেখে দেওয়া হবে। আসল ফাইল দিয়ে import পরীক্ষা হবে ২২টা ফাইলের সব ধরনের শিট দিয়ে।

## ১১. পুরনো ডেটা (সিদ্ধান্ত ২০২৬-১২-০৬)

1. **চালু কন্ট্রাক্টের আগের ইস্যুও আনা হবে।**
   - Accessories Import এর সময় PI নম্বর লেখা প্রতিটা কলাম একেকটা আগের ইস্যু হবে: ref_no = কলামের হেডার (যেমন NCL-26087), প্রতিটা জব ও আইটেমের USD।
   - তারিখ জানা না থাকলে import এর তারিখ বসবে, আর "Imported" চিহ্ন থাকবে।
   - Preview তে বাজেট, আগের ইস্যু আর বাকি তিনটাই দেখাবে, আর ফাইলের Total Purchase / Diff এর সাথে মিলছে কিনা যাচাই করবে।
   - আগের ইস্যু বাজেটের বেশি হলে (Excel এ "BUDGET OVER") import আটকাবে না, শুধু চিহ্ন দেবে। পরের নতুন ইস্যু আটকাবে।
2. **Statement এর পুরনো ২০৭টা সারি "Legacy" হিসেবে আনা হবে।**
   - শুধু মোট আসবে (জব আর আইটেম ছাড়া), Statement শিটে দেখাবে, ফিল্টার আর টোটালে গোনা হবে।
   - এগুলো থেকে ইস্যু করা যাবে না।
   - Excel এর ভুলগুলো (রিভিউতে পাওয়া) import রিপোর্টে আলাদা করে দেখানো হবে: সারি 199/223 এ একই জব দুবার, তারিখের সালের ভুল, #REF!।
   - Job No ধরে মিলিয়ে জব যুক্ত করা হবে।
   - ধাপ ৫ এ হবে।

খোলা প্রশ্ন আর নেই।

## ১২. যা তৈরি হয়েছে

### ধাপ ১ (২০২৬-১২-০৬)
- **মডিউল:** `app/Modules/PostBudget`। টেবিল: `psb_budgets`, `psb_budget_jobs`, `psb_budget_lines`, `psb_changes`। ইস্যুর টেবিল আসবে ধাপ ৩ এ।
- **পারমিশন:** `postbudget.view`, `.view_all`, `.create`, `.update`, `.delete`।
  - Merchandiser: view / create / update। Merchandising Head এর সাথে view_all আর delete।
  - Commercial: view + view_all।
  - Factory Admin: সব। Factory Manager: দেখা।
- **সাইডবার:** সেকশন "Budget" (আগে "Pre Budget")। মডিউল Post-Budget → ফোল্ডার Budget → Budget List, Post-Budget।
- **API:** `/api/v1/post-budget/` এর নিচে:
  - `meta`, `contracts`, `contracts/jobs`
  - `budgets` (তালিকা / তৈরি)
  - `budgets/{no}` (দেখা / বদল / মোছা)
  - `budgets/{no}/history`
- **বাজেট নম্বর:** PSB-&lt;বায়ার কোড&gt;-&lt;MMYY&gt;-&lt;ক্রম&gt;।
- **স্ক্রিন:**
  - Contract বাছাই: Order Summary এর Commercial Contract Number থেকে। DROPPED / Cancelled বাদ, খোঁজা যায়।
  - হাতে লেখার অপশন: contract আর buyer দুটোই হাতে।
  - জবের তালিকা: খোঁজা যায়, স্ক্রল হয়, টিক দেওয়াগুলো উপরে থাকে। অন্য বাজেটে থাকা জব আর Order Summary তে একই Job No এর দ্বিতীয় সারি বন্ধ থাকে।
  - খাতের গ্রিড: Excel থেকে paste করা যায়, `a+b` যোগ হয়, ভুল লেখা লাল দেখায়।
  - নিচে মোট আর মূল্যের %, তারপর Total Cost / CM / Other Utilities / Total %।
  - Save না করা পরিবর্তন থাকলে পাতা ছাড়ার আগে সতর্কবার্তা।
  - History আর Delete।
- **টেস্ট:** `tests/Feature/PostBudget/PostBudgetBudgetTest.php` (৫টা টেস্ট, সব পাস)।
- **ব্রাউজারে পরীক্ষা:** dev এ `PSB-CNA-1226-0001` তৈরি হয়েছে (কন্ট্রাক্ট 021/2024, ৪টা জব), রেখে দেওয়া হয়েছে।
- **সার্ভারে চালু করতে:** `migrate` → `PermissionSeeder` → `RoleSeeder` → `scripts/extract-i18n.php` → backend restart → `access:sync-menus`।

### ধাপ ২ (২০২৬-১২-০৬): Accessories Import
- **নতুন টেবিল:** `psb_issues`, `psb_issue_lines` (ইস্যুর স্ক্রিন আসবে ধাপ ৩ এ; এখন শুধু Import থেকে আসা আগের ইস্যু), `psb_import_maps` (কোম্পানির মনে রাখা কলাম-মেলানো)।
- **পার্সার:** `Support/AccSheet.php`।
  - হেডার সারি খোঁজে "Acc. Name" / "Acessories Item" / "Trims Items" দেখে।
  - কলাম মেলায় নাম দিয়ে। কোম্পানির মনে রাখা বাছাই আর ইউজারের বাছাই আগে আসে।
  - আসল আইটেম থাকে "Acessories Item" কলামে। সেটা থাকলে "Acc. Name" / "Item Code" শুধু বিবরণ।
  - জব শুরু হয় Job No থেকে, Job No ফাঁকা থাকলে Style থেকে। একই জব কয়েক ব্লকে থাকলে এক জব ধরা হয়।
  - "Total" লেখা সারি, আর লেবেল ছাড়া শুধু যোগফলের সারি, দুটোই টোটাল ধরা হয়।
  - Total Value আর Total Purchase এর মাঝের কলামগুলো PI।
  - ফর্মুলার cached মান পড়া হয়, অন্য ফাইলের link কখনো খোলা হয় না।
  - Cost/Dz থেকে মান হিসাব হয় শুধু যখন শিটে Total Value কলামই নেই।
- **Job No মেলানো:** পুরনো ধাঁচ (`NCL-26-00040`, `NCL-26 -00204`) আর নতুন (`26NCL00040`) একই জব ধরা হয় (`Contracts::jobKey`)।
- **API:**
  - `POST /post-budget/import/upload`: ফাইল ১ দিন token এ রাখা হয়, শিটের তালিকা ফেরত দেয়।
  - `POST /budgets/{no}/import/preview`
  - `POST /budgets/{no}/import`
  - ফ্রন্টএন্ডে আপলোড যায় `/api/post-budget/import` দিয়ে (server action এর ১ MB সীমা পেরিয়ে)।
- **Import এর নিয়ম:**
  - যে জবে Import হচ্ছে, তার Accessories লাইন পুরোটাই নতুন করে বসে, আগের Import এর ইস্যুসহ। তাই আবার Import করলে লাইন দুবার হয় না।
  - অ্যাপ থেকে ইস্যু হওয়া জব বদলানো যায় না।
  - নতুন আইটেম / সাপ্লায়ার মাস্টারে যোগ হয় (ইউজার চাইলে)।
  - PI কলাম আগের ইস্যু হিসেবে আসে (ISS-নম্বর, source IMPORT)।
  - শিটের যে জব বাজেটে নেই, তা নতুন জব হিসেবে যোগ হয়। Order Summary তে থাকলে তার সাথে link হয়।
- **সুরক্ষা:** ইস্যু আছে এমন বাজেট মোছা যায় না, ইস্যু আছে এমন জব বাদ দেওয়া যায় না।
- **স্ক্রিন:**
  - বাজেট পাতায় Accessories প্যানেল: জব ধরে আইটেম, সাপ্লায়ার, Unit, Rate, Cost/dz, বাজেট, ইস্যু, বাকি। বাজেট ছাড়ালে লাল।
  - Import ডায়ালগ: ফাইল → শিট (বাজেটের qty নামের শিট আগে বাছা হয়) → কলাম মেলানো → জব কোথায় যাবে (মেলা জব / নতুন জব / বাদ) → আইটেম ধরে বিস্তারিত → শিটের Grand Total আর Total Purchase এর সাথে মেলানো → অপশন → Import।
- **২২টা আসল ফাইলে যাচাই:** ১৭৭টা Accessories শিটের ১৬২টায় আমাদের যোগফল শিটের Grand Total এর সাথে হুবহু মিলেছে। বাকিগুলোতে হয় Grand Total সারিই নেই, নয়তো কিছু সারির মান ফাঁকা। preview তে এগুলো সতর্কবার্তা হিসেবে দেখায়।
- **টেস্ট:** `tests/Feature/PostBudget/PostBudgetImportTest.php` (৫টা), সব মিলিয়ে Post-Budget এর ১০টা টেস্ট পাস।
- **ব্রাউজারে পরীক্ষা:**
  - dev এ `PSB-CNA-1226-0003` (কন্ট্রাক্ট 042/25, ৬টা জব) এ `NCL-C&A-042-DEC-25.xlsx` এর "15000" শিট Import করা হয়েছে।
  - এসেছে ৮৯টা লাইন ($5,819.08, শিটের সাথে মেলে) আর ৬টা PI ইস্যু ($6,360.80, মেলে)।
  - দ্বিতীয়বার Import করেও লাইন দুবার হয়নি।
- **সার্ভারে চালু করতে:** `migrate` → `extract-i18n.php` → backend restart। এই ধাপে নতুন পারমিশন নেই।

### MATCHED (২০২৬-১২-০৬)
- CM খাতের নাম এখন "CM ETC."। হিসাব করা Other Utilities বাদ।
- MATCHED দেখা যায় তিন জায়গায়:
  - বাজেটের গ্রিডে প্রতিটা জবের সারিতে
  - মোটের সারিতে
  - নিচের কার্ডে, সাথে কত ডলার ভাগ হয়নি বা বেশি ভাগ হয়েছে
- Save এর পর না মিললে সতর্কবার্তা দেয়।
- Budget List এ MATCHED কলাম (লাল / সবুজ) আর "Not matched only" ফিল্টার আছে।
- **ধাপ ৩ এর জন্য সিদ্ধান্ত:** বাজেটের বেশি ইস্যু আটকানো হবে না। ইস্যু করার সময় সতর্কবার্তা দেবে, আর লাল চিহ্ন থাকবে।

### ধাপ ৩ (২০২৬-১২-০৬): ইস্যু
- **পারমিশন:**
  - `postbudget.issue`: Commercial / Store। সব বায়ারের বাজেট দেখা যায়, ইস্যু লগ দেখা যায়।
  - `postbudget.issue_cancel`: ইস্যু বাতিল। Head এর কাজ (HEAD_VERBS এ যোগ হয়েছে)।
  - কে পাবে:

    | রোল | পারমিশন |
    |---|---|
    | Commercial Executive | issue |
    | Commercial Head | issue + issue_cancel |
    | Store Manager | issue + issue_cancel |
    | Storekeeper | issue |
    | Factory Admin | সব |
- **মেনু:** Post-Budget → ফোল্ডার Issue → Issue, Issue Log।
- **API:**
  - `GET /post-budget/issue/contracts`: চালু বাজেটের কন্ট্রাক্ট, প্রতিটার বাজেট / ইস্যু / বাকি
  - `GET /issue/contract?contract=`: খাত, আইটেম আর জব ধরে লাইন
  - `GET /issue/suppliers`
  - `POST /issues`: বাজেটের বেশি হলে আগে `over` ত্রুটি দেয়, `confirm_over` দিয়ে আবার পাঠালে ইস্যু হয়
  - `POST /issues/{no}/cancel`: কারণসহ
  - `GET /issues`: লগ, তারিখ / কন্ট্রাক্ট / খাত / উৎস / লেখা / অবস্থা ধরে ফিল্টার
- **নিয়ম:**
  - ইস্যু হয় শুধু ওই কন্ট্রাক্টের চালু বাজেটের লাইনে।
  - আংশিক ইস্যু স্বাভাবিক।
  - বাজেটের বেশি ইস্যু নিশ্চিত করার পর হয়। অডিট লগে "OVER" লেখা থাকে, আর স্ক্রিনে বাকি লাল দেখায়।
  - বাতিল করলে ইস্যুর টাকা বাকিতে ফিরে আসে, আর লগে "Cancelled" থাকে।
  - ইস্যু হয়ে যাওয়া খাত বাজেট থেকে মোছা যায় না, অঙ্ক বদলানো যায় (ইস্যুর নিচে নামালেও চলে, তখন লাল দেখায়)।
- **স্ক্রিন:**
  - Issue: কন্ট্রাক্ট বাছাই → খাতের কার্ড (ক্লিক করলে সেই খাতের আইটেম) → আইটেমের তালিকা বাকিসহ → জব টিক (বাকিটা নিজে বসে) → সাপ্লায়ার (বাজেটের সাপ্লায়ার আগে থেকে বাছা), PI/WO, তারিখ, মন্তব্য → Issue → বাজেট ছাড়ালে নিশ্চিত করার ডায়ালগ। নিচে কন্ট্রাক্টের সব ইস্যু, বাতিল বোতামসহ।
  - কন্ট্রাক্ট বাছলে ঠিকানায় বসে (`?contract=`), পাতা রিলোড হয় না।
  - বাজেট পাতায় "Issue against this contract" বোতাম।
  - Issue Log: ফিল্টার আর টোটাল।
- **টেস্ট:** `PostBudgetIssueTest` (৪টা)। মোট Post-Budget টেস্ট ১৪টা, সব পাস।
- **ব্রাউজারে পরীক্ষা (কন্ট্রাক্ট 042/25):**
  - Yarn এ আংশিক ইস্যু: 4200 এর মধ্যে 3000, বাকি 1200।
  - পুরো ইস্যু: 2900।
  - বাজেটের বেশি: নিশ্চিত করার পর +150, বাকি −150 লাল।
  - ISS-000008 বাতিল করা হয়েছে।
  - dev এ ইস্যুগুলো রেখে দেওয়া হয়েছে।
- **সার্ভারে চালু করতে:** `PermissionSeeder` → `RoleSeeder` → `extract-i18n.php` → backend restart → `access:sync-menus`।

### ধাপ ৪ (২০২৬-১২-০৭): Statement, Column Setup, রিপোর্ট
- **Statement শিট** (ইউজারের সিদ্ধান্ত: পূর্ণ Column Setup):
  - Order Summary এর শিট কম্পোনেন্ট দিয়ে বানানো। প্রতি বাজেটে এক সারি।
  - টেবিল: `psb_groups`, `psb_columns`, `psb_column_events`। `psb_budgets.values` এ gin index।
  - **তিন ধরনের কলাম:**
    - বাজেট আর ইস্যু থেকে হিসাব হওয়া (`StatementCatalog::COMPUTED`, শুধু পড়া যায়): বাজেট নং, কন্ট্রাক্ট, বায়ার, তারিখ, অবস্থা, জব, Qty, Value, প্রতিটা খাত, Accessories Issued, Issued, Lines Over Budget।
    - ফর্মুলা (Column Setup থেকে বদলানো যায়): Total Cost, প্রতিটা খাতের %, FFABRIC %, MATCHED (সবুজ / লাল), Not Shared Out, Accessories Balance, Balance।
    - হাতে লেখা (Bulk Edit দিয়ে): Yarn (kg), Yarn / Woven / Embellishment Purchase, Remarks।
  - বাজেট Save, Import, ইস্যু বা ইস্যু বাতিল হলে সারিটা নিজে হালনাগাদ হয় (`StatementSheet::touch`)।
  - সব সারি একসাথে হালনাগাদ করার কমান্ড: `php artisan postbudget:refresh-statement [--company=DAL]`।
  - হেডার ফিল্টার, টোটাল সারি, Column View, Excel export (`StatementExcel`: শিরোনাম, গ্রুপের সারি, কলামের সারি, রঙের নিয়ম, টোটাল), প্রিন্ট (`/print/post-budget`)।
- **Statement Column Setup:**
  - Export Statement এর মতো: কলাম আর ফর্মুলা যোগ, রঙের নিয়ম, কে কোন কলাম দেখবে, freeze, History।
  - হিসাব হওয়া কলামে ফর্মুলা বসানো যায় না।
  - সেটআপ JSON এ রাখা হয় (`Database/Data/statement_column_setup.json`, ColumnSetups এ নিবন্ধিত)।
- **Contract Ledger:** ইস্যু স্ক্রিনের শুধু-দেখার রূপ। Merchandiser ও নিজের বায়ারের কন্ট্রাক্ট দেখতে পারে।
- **Pending Issue:** যেসব লাইন এখনো ইস্যু হয়নি, অথবা বাজেটের বেশি ইস্যু হয়েছে। খাত বা লেখা দিয়ে খোঁজা যায়, কন্ট্রাক্টে ক্লিক করলে Ledger খোলে।
- **ড্যাশবোর্ড:** চালু বাজেট, মূল্য, খরচ %, MATCHED না মেলা বাজেটের সংখ্যা, ইস্যু, বাকি, বাজেটের বেশি ইস্যু, খাত ধরে টেবিল, আর যেসব কন্ট্রাক্টে সবচেয়ে বেশি বাকি।
- **পারমিশন:**

  | পারমিশন | কে পাবে |
  |---|---|
  | `postbudget.export` | Merchandiser, Commercial, Factory Manager, Factory Admin |
  | `postbudget.columns.manage` | শুধু Admin (Setup ফোল্ডার) |
- **মেনু:** Post-Budget → Dashboard / Budget / Issue / Reports (Statement, Contract Ledger, Pending Issue) / Setup (Statement Column Setup)।
- **টেস্ট:** `PostBudgetStatementTest` (৫টা)। মোট Post-Budget টেস্ট ১৯টা, সব পাস।
- **ব্রাউজারে পরীক্ষা:** Statement, Excel, প্রিন্ট, Column Setup, Dashboard, Ledger আর Pending, সবগুলো dev এ চালিয়ে দেখা হয়েছে।
- **সার্ভারে চালু করতে:** `migrate` → `PermissionSeeder` → `RoleSeeder` → `extract-i18n.php` → backend restart → `access:sync-menus` → `postbudget:refresh-statement`। `Database/Data` ফোল্ডার www-data এর লেখার অনুমতিতে থাকতে হবে।
- **বাকি (ধাপ ৫–৬):** Revise R1, Statement এর ২০৭টা Legacy সারি import, আর Pre vs Post তুলনা।

### পরিবর্তন (২০২৬-১২-০৭): Post-Budget আসে অনুমোদিত Pre-Budget থেকে

- **ইউজারের কথা:** "Pre-Budget এ যেটা এপ্রুভ হবে সেটার উপর ডিপেন্ড করেই Post-Budget হবে।" Order Summary এর Contract দিয়ে আর বাজেট বানানো হয় না।
- **যা আসে:**
  - Contract, Buyer, Style / Job (জব না থাকলে Style ধরে)।
  - Qty, Value আর খাতের USD, যা Pre-Budget এর Budget Report এর সংখ্যা।
  - খাত মেলানো হয়েছে এভাবে: Yarn = Yarn Value; Woven = Woven Value; Knitting; Dyeing = Dyeing + Yarn Dyeing; AOP; Embellishment = Embellishment + Badge; CM ETC. = শুধু Pre-Budget এর CM ("CM COST PER DOZEN" লাইন)। ব্যবহারকারী (২০২৬-১২-০৭): CM আলাদা একটা মান, "CM + Other Utilities" নয়। Net FOB এর বাকি অংশ আনা হয় না, MATCHED এর gap এ দেখায়। Accessories আসে Excel import থেকে, তাই শুরুতে খালি।
  - যে খাতে Pre-Budget এ কিছু নেই, সেটা খালি থাকে (0 নয়)।
- **বদলানো যায়:** সব সংখ্যা বদলানো যায়, আর Style যোগ বা বাদ দেওয়া যায়।
- **একটাই:** একটা Pre-Budget থেকে একটাই Post-Budget হয় (`psb_budgets.pre_budget_id` / `pre_budget_no`)। দ্বিতীয়বার Save করলে আটকে যায়। তালিকায় যে Pre-Budget আগেই ব্যবহার হয়েছে তার পাশে ✓ আর Post-Budget নম্বর দেখায়।
- **হাতে লেখা:** "Pre-Budget থেকে নয়" টিক দিলে আগের মতো সব হাতে লেখা যায়।
- **Accessories:** আগের মতোই Excel Import থেকে আসে।
- **API:** `GET /post-budget/pre-budgets` (অনুমোদিত তালিকা, টিমের Buyer অনুযায়ী) আর `GET /post-budget/pre-budgets/{no}` (তার জব আর খাত)।
- **টেস্ট:** `PostBudgetFromPreBudgetTest` (৩টা)।
- **সার্ভারে চালু করতে:** `migrate` → `extract-i18n.php` → backend restart।
- **এরপর:** পরের ধাপগুলোর প্ল্যান ইউজারের সাথে আবার ঠিক হবে।

### পরিবর্তন (২০২৬-১২-০৭): CM, Total Cost এর ভেতরে, আর Budget List এ Delete

- খাতের নাম "CM ETC." থেকে বদলে শুধু **CM**। Statement এ CM % ও একইভাবে বদলেছে।
- **Total Cost এ এখন CM যোগ হয়।** তাই Total Cost = Yarn + Woven + Knitting + Dyeing + AOP + Embellishment + Accessories + CM। সব খাতই $ (USD) মান। CM কলাম বসেছে Total Cost এর ঠিক আগে।
- MATCHED = Total Cost ÷ Value। Not Shared Out = Value − Total Cost। Balance = Total Cost − Issued। CM আর আলাদা করে যোগ হয় না, কারণ সেটা এখন Total Cost এর ভেতরেই আছে।
- কোনো কোম্পানির Column Setup এ পুরনো নাম বা সূত্র থাকলে migration `2027_06_02_000500` সেটা বদলে দেয়। কোম্পানি নিজে কোনো সূত্র বদলে থাকলে সেটা ছোঁয় না। তারপর Statement এর হিসাব আবার করে।
- Budget List এর প্রতিটা সারিতে Delete বোতাম আছে (`postbudget.delete` লাগে)। ইস্যু থাকা বাজেট মোছা যায় না। মুছলে সেই বাজেটের Job আর Pre-Budget আবার নতুন Post-Budget বানানোর জন্য খালি হয়ে যায়।

### পরিবর্তন (২০২৬-১২-০৭): নম্বর, Yarn/Woven কন্ট্রাক্ট ধরে, Issue পাতা

- **Post-Budget এর নম্বর হবে তার Pre-Budget এর নম্বরই,** শুধু PB এর জায়গায় PSB: PB-CNA-1226-0006 থেকে PSB-CNA-1226-0006। হাতে লেখা বাজেটের নম্বর আলাদা "M" সিরিজে (PSB-CNA-1226-M0007), যাতে কখনো কোনো Pre-Budget এর নম্বরের সাথে না মেলে। মুছে ফেলা বাজেট আর তার নম্বর আটকে রাখে না (unique index শুধু যেগুলো মোছা হয়নি তাদের উপর)। আগে Pre-Budget থেকে বানানো বাজেটগুলোর নম্বর migration `000600` বদলে দিয়েছে।
- **Yarn আর Woven Fabric ইস্যু হয় কন্ট্রাক্ট ধরে, জব ধরে নয়।** Issue পাতায় পুরো কন্ট্রাক্টের জন্য একটাই লাইন দেখায় (সব জব, মোট বাজেট, ইস্যু, বাকি)। Save করলে অঙ্কটা জবগুলোর মধ্যে ভাগ হয়: প্রথমে প্রতিটা জবের বাকি অনুযায়ী, বাকির বেশি হলে বাড়তিটা বাজেট অনুযায়ী (ContractPool)। Issue Log, Pending Issue আর Statement এর "Lines Over Budget" এও এটা এক লাইন হিসেবে আসে।
- **Issue পাতা খুললে কোনো আইটেম দেখায় না।** উপরের কোনো খাতে ক্লিক করলে তবেই খোলে। Accessories এ ক্লিক করলে তার আইটেমগুলো আসে। অন্য খাতে ক্লিক করলে সরাসরি তার জব বা কন্ট্রাক্টের লাইন খোলে।

## ১৩. পরের ধাপের পরিকল্পনা (২০২৬-১২-০৭)

ব্যবহারকারীর সিদ্ধান্ত:
- পরের ধাপ Pre vs Post তুলনা।
- তুলনায় তিনটা অঙ্ক দেখাবে: Pre | Post | Issued।
- Pre-Budget রিভাইজ হলে Post-Budget ও রিভাইজ হবে। Merchandiser আগে দেখে নেবেন, তারপর Save করবেন।
- হাতে বদলানো অঙ্কের উপর শুধু Pre এর পরিবর্তনটুকু যোগ হবে।
- Pre-Budget এর রিভিশন অনুমোদনের অপেক্ষায় থাকলে ইস্যু বন্ধ থাকবে।
- পুরনো ২০৭টা সারি নিয়ে সিদ্ধান্ত পরে হবে।

### ১৩.০ ভিত্তি: Pre এর অঙ্ক Post এর সাথে রাখা

Post-Budget বানানোর সময় তার Pre-Budget এর প্রতিটা জবের প্রতিটা খাতের USD সাথে রেখে দেওয়া হবে। এটা রাখা হয় বাজেটের সাথে একটা ঘরে, `psb_budgets.pre_snapshot` (jsonb): জব ধরে Qty, Value আর সব খাত, আর Accessories আইটেম ধরে। কোন Pre রিভিশন থেকে আর কখন নেওয়া হয়েছে, সেটাও থাকে। (পরিকল্পনায় দুই জায়গায় রাখার কথা ছিল, তৈরির সময় এক ঘরে রাখা হয়েছে, কারণ এটা সহজ।) এতে দুটো কাজ হয়:
- তুলনা রিপোর্ট দ্রুত চলে। প্রতিবার Pre-Budget এর পুরো হিসাব (BudgetReport) আবার করতে হয় না।
- রিভাইজের সময় "Pre এর পরিবর্তন" (R1 − R0) এই রাখা অঙ্ক থেকেই বের হয়।

খাত মেলানো হবে আগের মতোই:
- Dyeing = Dyeing + Yarn Dyeing
- Embellishment = Embellishment + Badge
- CM = শুধু CM
- Accessories = Pre-Budget এর BOM, স্টাইলের Order Qty অনুযায়ী জবে ভাগ করা

যেসব Post-Budget এখন আছে (PSB-CNA-1226-0008), তাদের অঙ্ক একটা migration দিয়ে ভরে দেওয়া হবে।

### ১৩.১ ধাপ ৫: Pre vs Post vs Issued তুলনা

- **নতুন স্ক্রিন:** Post-Budget → Reports → **Pre vs Post**। কারা দেখবে: `postbudget.view` থাকলে নিজের বায়ার, `view_all` থাকলে সব।
- **প্রতিটা খাতে কলাম:** Pre | Post | Issued | Post − Pre ($ আর %) | Issued − Post ($)। খাতগুলো Yarn, Woven Fabric, Knitting, Dyeing, AOP, Embellishment, Accessories, CM। শেষে Total Cost (CM সহ), আর Value ($) এর সাথে % ও।
- **ভিউ:** Budget (ডিফল্ট), Contract, Buyer, Job। এর সাথে তারিখ বা মাস আর বায়ার দিয়ে ফিল্টার, আর খোঁজার বক্স।
- **এক বাজেটের বিস্তারিত:** সারিতে ক্লিক করলে খাতগুলো সারি হয়ে দেখাবে (Pre / Post / Issued / পার্থক্য)। জব ধরেও ভাঙা যাবে।
- **Accessories আইটেম ধরে:** Pre এর BOM আর Post এর import একই আইটেম মাস্টার ব্যবহার করে, তাই আইটেম ধরে মেলানো যায় (master id, না থাকলে নাম)। আইটেম | Pre | Post | Issued | পার্থক্য। শুধু এক পাশে থাকা আইটেম আলাদা চিহ্ন পাবে।
- **লাল চিহ্ন:** Post আর Pre এর পার্থক্য সীমার বেশি হলে লাল হবে। সীমা Post-Budget এর একটা সেটিং, ডিফল্ট ৫%। Issued যদি Post এর বেশি হয়, সেটাও লাল।
- **Pre-Budget ছাড়া হাতে বানানো Post-Budget:** Pre কলাম ফাঁকা থাকবে, আর "Pre-Budget নেই" চিহ্ন দেখাবে।
- Excel export, PDF (TablePdf), প্রিন্ট। Dashboard এ একটা কার্ড: মোট Pre, Post আর Issued।
- টেস্ট লেখা হবে, আর PSB-CNA-1226-0008 দিয়ে ব্রাউজারে দেখা হবে।

### ১৩.২ ধাপ ৬: Pre-Budget রিভাইজ হলে Post-Budget রিভাইজ

Pre-Budget এ এখন রিভাইজ যেভাবে চলে: Revise করলে অনুমোদিত বাজেটটা REVISED হয়ে যায় (যেমন ছিল তেমনই থাকে)। একই নম্বরে R1 তৈরি হয় DRAFT হিসেবে, আর সেটা আবার অনুমোদনের ধাপগুলো পেরোয়।

1. **রিভিশন চলার সময় ইস্যু বন্ধ (ব্যবহারকারীর সিদ্ধান্ত):**
   - Post-Budget যে Pre-Budget এর সাথে যুক্ত, তার নতুন কোনো রিভিশন যদি DRAFT, PENDING বা RETURNED অবস্থায় থাকে, তাহলে সেই Post-Budget থেকে নতুন ইস্যু করা যাবে না।
   - Issue পাতা আর বাজেট পাতায় দেখাবে "Pre-Budget R1 রিভাইজ হচ্ছে, ইস্যু বন্ধ"। API ও ইস্যু নেবে না।
   - বাজেট বদলানো যাবে।
   - রিভিশন CANCELLED হলে ইস্যু আবার চালু হবে।
2. **R1 অনুমোদিত হলে:**
   - Post-Budget এ দেখাবে "Pre-Budget R1 অনুমোদিত, রিভাইজ করুন"। Merchandiser নোটিশ পাবেন।
   - Post-Budget রিভাইজ না করা পর্যন্ত ইস্যু বন্ধই থাকবে।
3. **রিভাইজ পাতা:** প্রতিটা জব আর খাত ধরে দেখাবে: এখনকার Post | Pre R0 (রাখা অঙ্ক) | Pre R1 | পরিবর্তন (R1 − R0) | **নতুন Post = এখনকার Post + পরিবর্তন**।
   - নতুন Post এর অঙ্ক বদলানো যাবে।
   - উদাহরণ: Post এ Yarn ১,০৫০ (হাতে বদলানো), আর Pre ১,০০০ থেকে হয়েছে ১,২০০। তাহলে নতুন Post হবে ১,২৫০।
   - R1 এ নতুন স্টাইল বা জব থাকলে সেটা R1 এর অঙ্ক নিয়ে যোগ হবে।
   - R1 এ কোনো জব বাদ গেলে সেটা "বাদ দিন" চিহ্ন পাবে। তবে সেই জবে ইস্যু থাকলে বাদ যাবে না, সতর্কবার্তা দেবে।
   - বাজেট ইস্যুর নিচে নামানো যাবে না (এখনকার নিয়ম)।
   - Accessories আসে Excel import থেকে, তাই নিজে থেকে বদলাবে না। Pre এর BOM এ কী বদলেছে, সেটা শুধু দেখার জন্য দেখাবে।
4. **Save করলে:**
   - আগের Post (R0) এর জব আর খাতের পুরো ছবি `psb_revisions` এ রাখা হবে (কে, কখন, কোন Pre রিভিশন থেকে)।
   - বাজেট হবে R1: নম্বর PSB-CNA-1226-0006-R1, যা Pre এর R1 এর সাথে মেলে।
   - Pre-Budget এর link R1 এ সরে যাবে, আর রাখা Pre অঙ্ক R1 এর অঙ্ক দিয়ে বদলাবে।
   - আগের ইস্যুগুলো একই লাইনে থেকে যাবে।
   - এরপর ইস্যু আবার চালু হবে।
5. **ইতিহাস:** বাজেট পাতায় "Revisions" ট্যাব থাকবে, যেখানে R0, R1 … পাশাপাশি দেখা যাবে। Statement এ শুধু চালু রিভিশনটা এক সারিতে থাকবে।
6. Audit Log এ REVISE লেখা হবে। টেস্ট লেখা হবে। ব্রাউজারে দেখা হবে একটা Pre-Budget রিভাইজ করে (ব্যবহারকারীর অনুমতি নিয়ে)।

### ১৩.৩ ধাপ ৭: অনুসরণ আর বন্ধ করা (পরে, OK নিয়ে)

- **অনুমোদিত Pre-Budget যেগুলোর Post-Budget হয়নি:** কত দিন ধরে বাকি, সেটা সহ তালিকা আর Dashboard কার্ড। অনুমোদনের সময় Merchandiser কে নোটিশ যাবে (sheet notices ব্যবস্থা দিয়ে)।
- **Close / Reopen:**
  - শিপমেন্ট বা ইস্যু শেষ হলে বাজেট Close করা যাবে। তারপর আর বদলানো বা ইস্যু করা যাবে না।
  - Statement এ Closed দেখাবে।
  - Reopen করা যাবে নতুন পারমিশন `postbudget.close` থাকলে।

### ১৩.৪ ধাপ ৮: পুরনো ২০৭টা সারি

পরে সিদ্ধান্ত হবে (অংশ ১১ এর পরিকল্পনা রাখা আছে)।

### ধাপ ৫ (২০২৬-১২-০৭): Pre vs Post vs Issued — তৈরি হয়েছে

- **Pre এর অঙ্ক রাখা:** `psb_budgets.pre_snapshot` (migration `000700`), `PreBudgetSource::snapshot()` থেকে। Post-Budget বানানোর সময় নেওয়া হয়। আগের বাজেটগুলোর জন্য `postbudget:snapshot-pre` চালানো হয়েছে (`--all` দিলে আবার নেয়)।
- **হিসাব:** `Support/PrePostCompare`। খাতগুলো Yarn … CM, আর TOTAL (CM সহ)। জব মেলানো হয় `PreBudgetSource::key` দিয়ে (পুরনো NCL-26-00040 = 26NCL00040; জব না থাকলে স্টাইল)। Accessories আইটেম মেলানো হয় নাম দিয়ে (`AccSheet::squash`)।
- **API:**
  - `GET /post-budget/reports/compare` (view, head, from, to, buyer, q, pre=all|with|without)
  - `/reports/compare/{no}` (এক বাজেট)
  - `/reports/compare/excel` আর `/pdf` (TablePdf)
  - Dashboard এর `compare` কার্ড
- **স্ক্রিন:** Post-Budget → Reports → **Pre vs Post** (`/post-budget/compare`)। একটা খাত বাছলে ছয়টা কলাম দেখায়। "সব খাত" বাছলে প্রতিটা খাতে Pre | Post | Issued।
  - লাল সীমা (±%, ডিফল্ট ৫) পাতাতেই বদলানো যায়, আর ব্রাউজারে মনে থাকে। পরিকল্পনায় এটা সেটিং হওয়ার কথা ছিল, পাতায় রাখলে প্রত্যেকে নিজের মতো বদলাতে পারে।
  - সারিতে ক্লিক করলে নিচে খোলে: খাত ধরে, জব ধরে, Accessories আইটেম ধরে।
  - Excel আর PDF / প্রিন্ট। ফিল্টার পাতার ঠিকানায় থাকে।
- টেস্ট: `PostBudgetCompareTest`।

## ১৪. Pre-Budget এ Job No না থাকলে (পরিকল্পনা ২০২৬-১২-০৭, তৈরির আগে আলোচনা)

**সমস্যা (ব্যবহারকারী):**
- Pre-Budget এর সময় অনেক সময় Job No থাকে না। থাকে শুধু Style, কারণ Job No আসে অর্ডারের পরে।
- Post-Budget এর সময় Job No থাকে।
- ইস্যু হয় Job No ধরে।
- একটা Job এর মধ্যে একাধিক Style থাকতে পারে।

**ব্যবহারকারীর সিদ্ধান্ত:**
- Job No হাতে লেখা হবে (Order Summary থেকে বাছার দরকার নেই)।
- প্রতিটা সারিতে Job No না দিলে Save হবে না।
- Post-Budget এ দেওয়া Job No Pre-Budget এর requisition এও বসবে।

**এখন যেমন আছে:**
- Job No ছাড়া Style এর সারি Post-Budget ফর্মে আসে Job No এর ঘর খালি রেখে। সেখানে লেখা যায়।
- কিন্তু দুটো Style এ একই Job No লিখলে Save আটকে যায় ("জব দুবার আছে")।
- তুলনায় এই সারিগুলো মেলে না: Pre তে Style ধরে থাকে, Post এ Job ধরে।

**পরিকল্পনা:**
1. **এক Job এ একাধিক Style:**
   - Post-Budget এর একটা Job এ এখন থেকে Style এর তালিকা থাকবে (`psb_budget_jobs.styles`; পুরনো `style` থেকে ভরা হবে)।
   - ফর্মে Pre এর Style গুলো আলাদা সারিতে আসবে। একই Job No লেখা সারিগুলো Save এর সময় এক Job এ মিলে যাবে: Style এর তালিকা, আর Qty, Value আর প্রতিটা খাত যোগ হয়ে।
   - Save এর আগে ফর্মেই দেখাবে "এই সারিগুলো Job X এ এক হবে"।
   - পরে খুললে একটা Job এর সারি দেখাবে, Style গুলো সহ।
   - Pre তে আগে থেকেই একই Job এ কয়েকটা Style থাকলে, সেগুলো এখনকার মতোই একসাথে আসবে, শুধু Style এর তালিকা পুরোটা দেখাবে।
2. **কোন Pre সারি থেকে এসেছে, সেটা মনে রাখা:**
   - প্রতিটা Post Job মনে রাখবে সে Pre এর কোন সারিগুলো থেকে এসেছে (`psb_budget_jobs.pre_keys`)।
   - Pre vs Post তুলনা আর রিভাইজ (ধাপ ৬) এই link দিয়ে মিলবে। তাই Job No আর Style মিলতেই হবে, এমন নয়।
   - একাধিক Style এর Job এর সাথে মেলানো হবে সেই Style গুলোর Pre অঙ্কের যোগফল।
3. **Job No Pre-Budget এ ফেরত লেখা (ব্যবহারকারীর সিদ্ধান্ত):**
   - Save করলে সেই Style গুলোর requisition এর খালি Job No এ Post এর Job No বসবে।
   - অনুমোদিত Pre-Budget এর অঙ্ক বদলায় না, শুধু Job No বসে। Pre-Budget এর Audit Log এ লেখা থাকবে "Post-Budget PSB-… থেকে"।
   - যে requisition এ আগে থেকেই Job No আছে, সেটা ছোঁয়া হবে না।
   - Post এ পরে Job No বদলালে, Pre এর যে Job No গুলো এই Post থেকেই বসেছিল, শুধু সেগুলো বদলাবে।
   - তারপর Pre এর অঙ্ক আবার নেওয়া হবে (অঙ্ক একই থাকে, শুধু Job ধরে সাজানো হয়)।
4. **Pre তে আগে থেকে Job No থাকলে:** Post এ সেটা শুধু দেখা যাবে, বদলানো যাবে না (অনুমোদিত Pre থেকে আসে)। হাতে যোগ করা নতুন Job এর Job No লেখা যাবে।
5. **ইস্যু:** Job No ধরে, এখনকার মতোই। একাধিক Style এর Job হলে Issue পাতায় Job এর পাশে Style গুলো দেখাবে।
6. **ধরে নেওয়া হয়েছে:** একটা Style একটাই Job এ যায়। একটা Style ভেঙে একাধিক Job হলে জানাবেন, তখন "ভাগ করুন" বোতাম যোগ হবে।

**ক্রম:** এটা ধাপ ৬ (রিভাইজ) এর আগে করা ভালো, কারণ রিভাইজে Pre এর পরিবর্তন এই link ধরেই Job এ যাবে। প্রস্তাব: এটা **ধাপ ৫খ**।

### ধাপ ৫খ (২০২৬-১২-০৭): এক জবে একাধিক স্টাইল, জব নম্বর প্রি-বাজেটে — তৈরি হয়েছে

- **টেবিল (migration `000800`):**
  - `psb_budget_jobs.styles`: স্টাইলের তালিকা। `style` এ সব স্টাইল কমা দিয়ে থাকে, তাই ইস্যু আর রিপোর্টের পাতায় সব দেখায়।
  - `psb_budget_jobs.pre_keys`: জব প্রি-বাজেটের কোন সারিগুলো থেকে এসেছে।
  - `psb_budgets.job_writes`: কোন রিকুইজিশনে এই বাজেট কোন জব নম্বর লিখেছে।
- **প্রি-বাজেটের সারি এখন স্টাইল ধরে** (`PreBudgetSource::rowKey`, যেমন `STYLE:2265515`)। কারণ জব নম্বর পরে আসে বা বদলায়, স্টাইল একই থাকে। আগের বাজেটগুলোর রাখা অঙ্ক আবার নেওয়া হয়েছে, আর জবগুলো জব নম্বর বা স্টাইল দেখে যুক্ত করা হয়েছে (`PreBudgetSource::match`)।
- **সংরক্ষণ:**
  - একই জব নম্বরের সারিগুলো এক জব হয়: স্টাইলের তালিকা আর `pre_keys` একসাথে হয়, পরিমাণ, মূল্য আর খাতগুলো যোগ হয়।
  - আগে একই জব দুবার দিলে আটকাত, এখন মিলে যায় (ব্যবহারকারীর সিদ্ধান্ত)।
  - প্রি-বাজেটে যে স্টাইলের জব নম্বর আছে, তা বদলালে আটকায় (`v.job_from_pre`)।
  - একটা স্টাইল দুটো জবে দিলে আটকায় (`v.style_two_jobs`)।
  - কোনো সারিতে জব নম্বর না থাকলে আটকায়।
- **প্রি-বাজেটে জব নম্বর লেখা** (`Support/PreJobWriter`):
  - যেসব রিকুইজিশনের জব নম্বর খালি আর যেগুলো অর্ডার সামারির সাথে যুক্ত নয়, সেগুলোতে লেখা হয়।
  - পরে জব নম্বর বদলালে শুধু এই বাজেটের লেখাগুলো বদলায়।
  - রিকুইজিশনের পরিবর্তনের খাতায় EDIT হিসেবে লেখা থাকে ("পোস্ট-বাজেট … থেকে"), দলের কাছে নোটিশ যায় না।
- **ফর্ম:**
  - প্রি-বাজেটের প্রতিটা স্টাইল আলাদা সারিতে আসে।
  - জব নম্বর না থাকলে লাল ঘরে লিখতে বলে।
  - প্রি-বাজেট থেকে আসা জব নম্বর বদলানো যায় না।
  - একই জব নম্বরের সারিতে দেখায় "২টা স্টাইল → এক জব …"।
- **তুলনা:** জব মেলে `pre_keys` দিয়ে। প্রি-বাজেটের যে সারি কোনো জব নেয়নি, সেটা "শুধু প্রি তে" হিসেবে দেখায়।
- টেস্ট: `PostBudgetJobStylesTest`। আর `PostBudgetBudgetTest` এ "একই জব দুবার" এখন এক জব হয়।

### ধাপ ৬ (২০২৬-১২-০৭): প্রি-বাজেট রিভাইজ হলে পোস্ট-বাজেট রিভাইজ — তৈরি হয়েছে

- **অবস্থা দেখা** (`Support/PreRevision`): পোস্ট-বাজেটের প্রি-বাজেটের নতুন কোনো রিভিশন থাকলে দুই অবস্থা হয়। বাতিল (CANCELLED) রিভিশন গোনা হয় না।
  - `revising`: নতুন রিভিশন খসড়া, অপেক্ষায় বা ফেরত।
  - `ready`: নতুন রিভিশন অনুমোদিত, পোস্ট-বাজেট এখনো রিভাইজ হয়নি।
- **ইস্যু বন্ধ:** দুই অবস্থাতেই সেই বাজেট থেকে ইস্যু নেয় না (`issue.v.pre_revising`)।
  - ইস্যুর পাতায় হলুদ ঘরে কারণ দেখায়, আর সেই লাইনের টিক বন্ধ থাকে।
  - বাজেটের পাতায় ব্যানার দেখায়।
  - বাজেটের তালিকায় "ইস্যু বন্ধ" বা "রিভাইজ দরকার" চিহ্ন দেখায়।
- **নোটিশ:** প্রি-বাজেটের রিভিশন অনুমোদন হলে (`PbBudget::approve()` থেকে `PreRevision::approved`), যিনি পোস্ট-বাজেট বানিয়েছেন আর যিনি শেষ বদলেছেন, তাঁরা নোটিশ পান। নোটিশের ধরন `PSB_REVISE_NEEDED`, লিংক যায় রিভাইজের পাতায়।
- **রিভাইজের পাতা:** `/post-budget/revise?budget=PSB-…`, মেনুতে নেই, লাগে `postbudget.update`। হিসাব হয় `Support/PostRevise::preview` এ।
  - প্রতিটা জবে আর খাতে দেখায়: এখন | প্রি আগে | প্রি পরে | পরিবর্তন | নতুন (= এখন + পরিবর্তন)। নতুন অঙ্ক বদলানো যায়।
  - প্রি-বাজেটে নতুন স্টাইল এলে নতুন সারি হয়।
  - প্রি-বাজেটে বাদ গেলে সংরক্ষণে মুছে যায়। তবে ইস্যু থাকলে বা "রেখে দিন" টিক দিলে থাকে।
  - অ্যাক্সেসরিজ শুধু দেখায়: প্রি-বাজেটের BOM আগে কত ছিল, পরে কত।
- **সংরক্ষণ** (`POST /budgets/{no}/revise`):
  - আগের সংস্করণ `psb_revisions` এ রাখা হয় (migration `000900`, `PostRevise::freeze`)।
  - জবগুলো নতুন অঙ্কে বদলায়। বাজেটের নম্বর হয় PSB-…-R1 (প্রি-বাজেটের রিভিশন নম্বর অনুযায়ী)।
  - প্রি-বাজেটের সম্পর্ক নতুন রিভিশনে যায়, আর তুলনার জন্য তার অঙ্ক নতুন করে রাখা হয়।
  - পরিবর্তনের খাতায় REVISE লেখা হয়। ইস্যুগুলো একই লাইনে থাকে। এরপর ইস্যু আবার চালু হয়।
- **আগের সংস্করণ:** বাজেটের পাতায় "আগের সংস্করণ (n)" বোতাম আছে। সেখানে প্রতিটা সংস্করণ আর এখনকারটা পাশাপাশি দেখায়, খাত ধরে আর জব ধরে (`GET /budgets/{no}/revisions`)।
- **এক প্রি-বাজেট নম্বরে একটাই পোস্ট-বাজেট:** যেকোনো রিভিশন থেকে বানানো হলেও। প্রি-বাজেট বাছার তালিকায় R1 "ব্যবহৃত" দেখায়।
- টেস্ট: `PostBudgetReviseTest`।

### ধাপ ৭ (২০২৬-১২-০৭): পোস্ট-বাজেট বাকি, নোটিশ, বন্ধ আর আবার খোলা — তৈরি হয়েছে

- **পোস্ট-বাজেট বাকি** (`/post-budget/awaiting`): মেনুতে বাজেট ফোল্ডারে আছে। দেখায় অনুমোদিত প্রি-বাজেট, যার কোনো রিভিশন থেকেই পোস্ট-বাজেট হয়নি। সবচেয়ে পুরনো অনুমোদন আগে।
  - প্রতিটা সারিতে থাকে: বায়ার, কন্ট্রাক্ট, স্টাইলের সংখ্যা, জব, অনুমোদনের দিন, আর কত দিন অপেক্ষা (৭ দিনের বেশি হলে লাল)।
  - "পোস্ট-বাজেট বানান" বোতাম `/post-budget/budget?pre=PB-…` খোলে, যেখানে সেই প্রি-বাজেট আগে থেকেই বাছা থাকে।
  - ড্যাশবোর্ডে কার্ড: "পোস্ট-বাজেট বানানো বাকি"।
  - হিসাব হয় `PreBudgetSource::awaiting` এ।
- **নোটিশ:** প্রি-বাজেট প্রথমবার অনুমোদন হলে, যিনি বানিয়েছেন আর যিনি শেষ বদলেছেন, তাঁরা নোটিশ পান। নোটিশের ধরন `PSB_POST_NEEDED`, পাঠানো হয় `PreRevision::approved` থেকে। লিংকে প্রি-বাজেট আগে থেকেই বাছা থাকে।
- **বন্ধ / আবার খোলা:**
  - নতুন অনুমতি `postbudget.close` (Merchandising Head, Commercial Head আর Factory Admin পান)।
  - বন্ধ করলে আর বদলানো বা ইস্যু করা যায় না। Statement এ "Closed" দেখায়। কারণ আর তখন কত ইস্যু বাকি ছিল, লগে থাকে।
  - আবার খুললে আবার চালু হয়। শর্ত: এর জবগুলো এর মধ্যে অন্য কোনো চালু বাজেটে চলে যায়নি।
  - বাজেটের তালিকায় "Closed" চিহ্ন দেখায়।
  - `POST /budgets/{no}/close` আর `/reopen`।
- **সার্ভারে দিতে হবে:** PermissionSeeder, RoleSeeder, `access:sync-menus`। কারণ নতুন অনুমতি `postbudget.close` আর নতুন মেনু "পোস্ট-বাজেট বাকি"।
- টেস্ট: `PostBudgetCloseTest`।

### পরিবর্তন (২০২৬-১২-০৮): অ্যাক্সেসরিজ সম্পাদনা, পরিষ্কার URL, অনুমোদনের পাতা

- **অ্যাক্সেসরিজ সম্পাদনা:** এক্সেল ইমপোর্ট থেকে আসা লাইনগুলো দরকার হলে বদলানো যায়।
  - কী কী বদলানো যায়: আইটেম (মাস্টার থেকে), বিবরণ, সাপ্লায়ার (মাস্টার থেকে), নমিনেটেড, ইউনিট (ইউনিট মাস্টার থেকে), রেট, Cost/dz, বাজেট USD, মন্তব্য। যেকোনো জবে লাইন যোগ করা যায়, লাইন মোছা যায়।
  - ইস্যু হওয়া লাইন ইস্যুর নিচে নামানো, অন্য জবে সরানো বা মোছা যায় না।
  - সব একসাথে সংরক্ষণ হয় (`PUT /budgets/{no}/accessories`)। ইতিহাসে ACC_EDIT হিসেবে লেখা থাকে।
  - অনুমতি নতুন `postbudget.accessories`। আপাতত শুধু মার্চেন্ডাইজিং হেড পান (`RoleBlueprint::HEAD_ONLY`; মার্চেন্ডাইজারকে দিতে হলে সেখান থেকে সরাতে হবে)। ফ্যাক্টরি অ্যাডমিনও পান।
  - বাজেটের পাতায় অ্যাক্সেসরিজ অংশে "সম্পাদনা" বোতাম আছে (`acc-editor.jsx`)।
- **পরিষ্কার URL:**
  - নোটিশের লিংকের `?notice=<id>` এখন proxy.js একটা কুকিতে রাখে ("পাতা|আইডি", ৩০ মিনিট), তারপর পরিষ্কার ঠিকানায় পাঠিয়ে দেয়। ছাঁকনি আগের মতোই কাজ করে। "Show all" চাপলে কুকি মুছে যায়।
  - অনুমোদনের পাতা খোলে ডকুমেন্টের নম্বর দিয়ে: `/approvals/PB-CNA-1226-0008`। নম্বরটা `approval_requests.ref_no` এ রাখা হয় (Approval migration `000100`; অনুরোধ তৈরির সময়ই বসে)। পুরনো আইডির লিংকও কাজ করে।
- **অনুমোদনের পাতার নতুন নকশা:** সব ধরনের অনুমোদনের জন্য একটাই নকশা।
  - কে পাঠিয়েছেন, কখন, কোন ধাপে আছে।
  - ডকুমেন্ট খোলা আর প্রিন্টের বোতাম।
  - ডকুমেন্টের নিজের বিবরণ (`approvalDetails()`)। প্রি-বাজেটে দেখায়: মূল তথ্য, খরচের ভাগ (নেট FOB এর % আর বার), স্টাইল ধরে টেবিল।
  - প্রতিটা ধাপে: কারা স্বাক্ষর করতে পারেন, কে করেছেন, কখন, কী মন্তব্য।
  - ইতিহাসে নামসহ সব কাজ।
  - ডকুমেন্টের লিংকে এখন `?budget=` থেকে যায় (আগে হারিয়ে যেত)।

### পরিবর্তন (২০২৬-১২-২৩): এক জবের প্রতিটা স্টাইল আলাদা ঘরে, নিজের সংখ্যাসহ
- ব্যবহারকারী: "পরিমাণ, মূল্য ইত্যাদি আলাদা করে দেখাতে হবে, তা নাহলে কোন স্টাইলের কত ভেলু তা বোঝা যাবে না"। আগে সংরক্ষণের পর একই জবের স্টাইলগুলো যোগ হয়ে এক ঘরে মিশে যেত।
- এখন জবের প্রতিটা স্টাইল আলাদা ঘরে থাকে: তার নিজের পরিমাণ, মূল্য আর প্রতিটা খাতের USD, যেভাবে লেখা হয়েছিল। শেষ স্টাইলের নিচে নীল ঘরে থাকে **জবের মোট**।
- অ্যাক্সেসরিজ আর MATCHED থাকে জবের মোটের ঘরে, কারণ অ্যাক্সেসরিজ আসে জব ধরে।
- জব নিজের মোট আগের মতোই রাখে। তাই ইস্যু, স্টেটমেন্ট, Pre vs Post আর রিপোর্ট যেমন ছিল তেমনই চলে। স্টাইলের ভাগ থাকে `psb_budget_jobs.style_rows`-এ (একটা স্টাইল হলে খালি থাকে)।
- আগে সংরক্ষণ করা জব (এক ঘরে একাধিক প্রি-বাজেট স্টাইল): মাইগ্রেশনে, বা পরের বার সংরক্ষণে, প্রি-বাজেটের সংখ্যা ধরে ভাগ হয়। হাতে করা বদল যায় সবচেয়ে বেশি মূল্যের স্টাইলে।
- প্রি-বাজেট রিভাইজ হলে: প্রতিটা স্টাইল পায় শুধু নিজের বদল। রিভিউতে জবের সংখ্যা হাতে বদলালে, সেই পার্থক্য যায় সবচেয়ে বেশি মূল্যের স্টাইলে।
- প্রি-বাজেট ছাড়া হাতে লেখা জবের পুরনো এক-ঘরের সংখ্যা ভাগ করা যায় না। সেগুলো আগের মতো এক ঘরে থাকে, দরকার হলে আবার আলাদা ঘরে লিখতে হবে।
- **সার্ভারে চালু করতে:** `migrate` (`2027_06_02_001000_post_budget_style_rows`) → `extract-i18n.php` → backend restart → frontend build।
- পরীক্ষা: `PostBudgetStyleRowsTest`।

### পরিবর্তন (২০২৬-১২-২৩): একটা স্টাইল একাধিক জবে ভাগ
- ব্যবহারকারী দুটো সিদ্ধান্ত দিয়েছেন:
  - ভাগ বোতাম থাকবে, পরিমাণ লিখলে বাকিটা নিজে হিসাব হবে।
  - রিকুইজিশনে দুই জব নম্বরই লেখা হবে।
- আগে প্রি-বাজেটের একটা স্টাইল একটাই জবে যেত, আর অন্য জবে দিলে সংরক্ষণ হতো না।
- **ভাগ বোতাম (কাঁচির ছবি):** প্রতিটা স্টাইলের ঘরে থাকে। চাপলে একই স্টাইলের একটা নতুন ঘর আসে, প্রি-বাজেটের সাথে যুক্ত। নতুন ঘরে জব নম্বর আর পরিমাণ লিখতে হয়।
- **নিজে হিসাব:** মূল্য আর প্রতিটা খরচ পরিমাণের অনুপাতে নিজে ভাগ হয়। যে ঘর থেকে ভাগ করা হয়েছিল, সেখানে বাকিটা থাকে, তাই স্টাইলের মোট আগের মতোই থাকে। স্টাইলের নিচে কমলা লেখায় দেখায় "N টা জবে · স্টাইলের মোট … পিস"।
- **ভুল ঠেকানো:** কোনো সংখ্যা ০-এর নিচে গেলে সংরক্ষণ হয় না।
- **প্রি-বাজেটে জব নম্বর দেওয়া থাকলে:** ভাগ শুধু প্রি-বাজেটে দেওয়া জব নম্বরগুলোর মধ্যেই করা যায়।
- **Pre vs Post আর রিভাইজ:** যে স্টাইল কয়েকটা জবে ভাগ হয়েছে, তার প্রি-বাজেটের সংখ্যা আর রিভাইজের বদল প্রতিটা জব পায় নিজের পরিমাণের অনুপাতে। হিসাব হয় `StyleRows::shares` দিয়ে।
- **রিকুইজিশন:** সেই স্টাইলের রিকুইজিশনে সব জব নম্বর লেখা হয়, যেমন "26NCL00901, 26NCL00911"।
- পরীক্ষা: `PostBudgetStyleRowsTest::test_one_style_split_over_two_jobs`।

### পরিবর্তন (২০২৬-১২-২৩): ঘরে বর্ডার, প্রি-বাজেটে মূল্য নেই এমন খাত বন্ধ
- ব্যবহারকারীর অভিযোগ ছিল, বর্ডার না থাকায় কোন ঘরে লেখা যায় বোঝা যেত না। এখন লেখার ঘরে স্পষ্ট বর্ডার আছে। শুধু দেখার ঘরে বর্ডার নেই।
- প্রি-বাজেটে যে স্টাইলের যে খাতে মূল্য নেই, পোস্ট-বাজেটে সেই খাত বন্ধ থাকে, ডোরাকাটা ধূসর দেখায়। ভাগ করা ঘরেও একই নিয়ম।
- আগে থেকে মূল্য লেখা থাকলে ঘরটা লাল দেখায়। মুছে না দিলে সংরক্ষণ হয় না।
- সার্ভারেও একই নিয়ম আছে (`postbudget.v.head_not_in_pre`), তবে রিভাইজে প্রযোজ্য নয়, কারণ রিভাইজ প্রি-বাজেটকেই অনুসরণ করে। পাতা খাতের তালিকা পায় `pre_heads` থেকে।
- হাতে লেখা বাজেটে (প্রি-বাজেট ছাড়া) কোনো খাত বন্ধ থাকে না।

### পরিবর্তন (২০২৬-১২-২৩): সেভের পর তালিকা, ফাইল বাছাই, কয়েক শিট একসাথে, জব বাছাই, Accessories মোছা
- **সেভের পর:** নতুন বা পুরনো, যেকোনো বাজেট সেভ হলে Budget list পাতায় ফিরে যায় (ব্যবহারকারীর সিদ্ধান্ত)।
- **ফাইল বাছাই:** ব্রাউজারের নিজের "Browse… No file selected" এর জায়গায় সাজানো ঘর (`FileInput`)। ফাইল বাছাই করলেই পড়া শুরু হয়। Upload বোতাম থাকে আবার পড়ার জন্য।
- **কয়েক শিট একসাথে:** শিটের তালিকায় টিক দিয়ে কয়েকটা শিট একসাথে আনা যায়। সব শিটের জব এক টেবিলে আসে, পাশে শিটের নাম থাকে। শিটের Grand Total যোগ হয়ে মেলানো হয়। কলাম মেলানো হয় শিট ধরে আলাদা আলাদা (`sheets[]` + `maps[i]`)।
  - একটা জবে দুই শিট থেকে লাইন এলে দুটোই যোগ হয়, পুরনো লাইন একবারই মোছে। কমলা লেখায় জানায়: "শিট … থেকেও আসছে"।
  - কয়েক শিট হলে জবের চাবি হয় `শিটের ক্রম:জব`, যেমন `1:26NCL00906`। এক শিট হলে আগের মতো।
- **জব বাছাই:** প্রতিটা জবের পাশে টিক। টিক তুলে দিলে সেই জব বাদ যায়। মাথার টিকে সব জব একসাথে বাছাই বা বাদ দেওয়া যায়।
- **Accessories মোছা:** Accessories অংশে "সব অ্যাক্সেসরিজ মুছুন" বোতাম, আর প্রতিটা জবের সারিতে মোছার বোতাম। ইমপোর্টের সাথে PI কলাম থেকে আসা ইস্যুও মুছে যায়। যে জবে এখানে (অ্যাপে) ইস্যু হয়েছে, তার লাইন থাকে। সার্ভারে `DELETE /post-budget/budgets/{no}/accessories` (`job_no` না দিলে সব), ইতিহাসে `ACC_CLEAR`।
- **জব ও স্টাইল ধরে ভাঁজ:** Accessories তালিকা আর সম্পাদনা, দুই জায়গাতেই প্রতিটা জবের মাথায় তার স্টাইলগুলো আর কোন শিট থেকে এসেছে দেখায়। মাথায় চাপলে ভাঁজ খোলে বা বন্ধ হয়। সম্পাদনায় "সব খুলুন / সব বন্ধ", আর জবের সব লাইন একসাথে মোছার বোতাম আছে (ইস্যু হওয়া লাইন থাকে)।
- পরীক্ষা: `PostBudgetImportTest::test_several_sheets_at_once_a_job_left_out_and_accessories_deleted`।
