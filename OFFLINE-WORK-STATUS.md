# Offline Work — Scope aur Current Status

Last reviewed: 14 December 2026
Project: `supremehotelsng`

## Maqsad

Internet disconnect hone par supported modules mein kaam jari rakhna, changes browser mein save karna aur connection wapas aane par server ke saath synchronize karna.

Yeh document current working tree ke code ki bunyaad par banaya gaya hai. POS create ka offline refresh/search isolated Chrome profile mein verify hua hai; user ke apne browser aur baqi modules ki acceptance checklist abhi pending hai.

## Current Implementation ka Scope

| Module | Code mein maujood offline scope |
| --- | --- |
| Workspace | Permission ke mutabiq form templates aur records ki local preparation, offline navigation aur rendering |
| Dashboard | Saved dashboard data, filters aur supported module routes ki handling |
| Products | Local product data aur create/update/delete synchronization; har product type aur field ki coverage acceptance testing mein confirm karni hai |
| Customers / Suppliers | Local directory, create/update/delete queue aur server sync |
| Customer Groups | Create/update/delete queue aur sync |
| POS | Product/customer search, category/brand filters, cart, cash/credit/multiple payments, draft/quotation/suspend, create/update/delete queue aur register/version checks |
| POS supporting controls | Staff referral lookup, prepared service forms, saved rewards display, quick customer/product dependencies, incoming stock, expense queue aur deferred register closing |
| POS list actions | Native View/Payments/Invoice URL snapshots; Delete, Shipping, Sell Return, invoice activation aur email/SMS notification ki offline queue |
| Direct Draft Create | `sells/create?status=draft`: prepared native form, product/customer search, local draft queue aur idempotent reconnect sync |
| Sales Orders | Existing create/list/view/edit/delete, filters, product/customer lookup, local order IDs aur permitted status updates; reconnect par idempotent server sync |
| Purchase Entries | Prepared native list/create pages, supplier/product lookup, local create queue aur duplicate-safe server confirmation |
| Purchase Orders | Prepared native list/create pages, supplier/product rows aur create synchronization; shared status server par confirm hota hai |
| Purchase Requisitions | Prepared native list/create pages, location ke low-stock products, local requests aur create synchronization |
| Stock Adjustments | Prepared native list/create/View pages, location products, local create/delete queue aur confirmed stock deduction/reversal |
| Stock Transfers | Prepared native list/create/View pages, source product lookup, local create/delete queue aur confirmed stock synchronization |
| Expenses | Prepared native list/create/edit/View pages, Add/View Payments, expense lookups, local create/update/delete/payment queue aur versioned server confirmation |
| Accounts | Prepared `account/account` list, offline Add/Edit forms, account-type references aur versioned account synchronization |
| Account Book | Downloaded account ledger rows, local balance, credit/debit view aur direct offline account-book route |
| Account Types | Offline Add/Edit/Delete queue, parent-type validation aur account-usage delete protection |
| Balance Sheet | Offline balance-sheet page aur downloaded account-ledger totals |
| Inventory Requests | Create/update/delete, approve aur accept operations ki sync handling |
| Users | Offline forms/data aur dedicated user synchronization |
| Variation Templates | Dedicated local adapter aur synchronization |
| Selling Price Groups | Dedicated local adapter aur synchronization |
| Units | Dedicated local adapter aur synchronization |
| Categories | Product categories ke liye offline route handling aur dedicated synchronization |
| Brands | Dedicated local adapter aur synchronization |
| Warranties | Dedicated local adapter aur synchronization |

Operations user permissions, business rules aur prepared local data ke mutabiq available hoti hain. Yeh list poori application ke har page ki offline support ka daawa nahi karti.

## Offline Flow

1. User online login karta hai aur server session verify hota hai.
2. Workspace templates, reference data aur supported records browser mein prepare hote hain.
3. Connection band hone par prepared local data aur forms use hote hain.
4. Supported changes local queue mein unique operation ID ke saath save hote hain.
5. Connection aur valid server session milne par registered module adapters queue synchronize karte hain.
6. Server ki matching acceptance milne par queue entry remove hoti hai. Failure ya conflict ki entry device par rehti hai.

## Storage aur Sync ke Rules

- Browser data native IndexedDB mein store hota hai; main stores `meta`, `records` aur `queue` hain.
- Local records business, user aur location scope ke saath rakhe jate hain.
- Offline access ki configured muddat `8 hours` hai: `config/offline.php`.
- Expired ya locked local session ko dobara online verification chahiye.
- Local identity metadata mein session cookies, credentials aur CSRF token persist nahi kiye jate.
- Sync mein browser Web Locks use hote hain, taake multiple tabs ek saath wahi queue replay na karein.
- Server par `offline_operations` table operation ID, payload fingerprint aur result rakhti hai, taake retry se duplicate operation na bane.
- Existing records ki relevant operations version checks karti hain; server par record badal chuka ho to conflict aa sakta hai.
- Server sync ke waqt current identity, permissions aur business rules dobara check karta hai.
- Arbitrary legacy POST requests offline replay nahi hote; module ka registered adapter hona zaroori hai.

## ContactController mein Related Kaam

`app/Http/Controllers/ContactController.php` mein:

- Customer/supplier directory ke liye `offlineMarkup()` forms, actions aur permissions prepare karta hai.
- `offlineBatchSnapshots()` workspace preparation ke waqt contact snapshots deta hai.
- Customer aur supplier table responses mein `offline_meta` add hota hai.
- Contact aur customer group writes ka dedicated endpoint `/offline/parties/sync` hai.
- Related files: `public/js/offline-directory.js`, `app/Services/OfflineParties.php` aur `resources/views/contact/partials/offline_actions.blade.php`.

## Important Files

| Hissa | Files / folders |
| --- | --- |
| Browser storage | `public/js/offline-store.js` |
| Queue aur retry | `public/js/sync-manager.js` |
| Connection handling | `public/js/offline-handler.js` |
| Workspace | `public/js/offline-workspace.js`, `public/js/offline-workspace-render.js`, `app/Services/OfflineWorkspace.php` |
| Module adapters | `public/js/offline-*.js` |
| Server endpoints | `app/Http/Controllers/Offline*Controller.php`, `routes/web.php` |
| Server business logic | `app/Services/Offline*.php` |
| Operation tracking | `app/OfflineOperation.php`, `database/migrations/2026_11_12_000001_create_offline_operations_table.php` |
| Service worker | `public/serviceworker.js`; `public/service-worker.js` compatibility entry point hai |
| Offline UI | `public/offline.html`, `public/css/offline.css`, `resources/views/layouts/partials/offline.blade.php` |
| Configuration | `config/offline.php` |

## Known Limits aur Conditions

- Pehli dafa preparation aur server verification ke liye connection chahiye. Jo data prepare nahi hua, uski offline availability assume nahi karni.
- Offline save server confirmation nahi hota; pending queue ka sync complete hona zaroori hai.
- Browser storage clear karne se local data aur unsynced queue delete ho sakti hai.
- Safe queue synchronization ke liye browser mein Web Locks support chahiye.
- Product images offline upload nahi hotin aur sync ke liye store nahi hotin. Product sync hone ke baad Edit Product se images dobara select karni hoti hain.
- POS sync original open register, sale version, allowed edit period aur returns jaise server checks se ruk sakti hai.
- Conflict entries automatic sync mein skip hoti hain; unka result review aur resolution zaroori hai.
- Local stock, totals aur records last prepared snapshot par depend karte hain; latest server values reconnect ke baad confirm hoti hain.

### Live POS stock-mapping report - 12 December 2026

- User-reported operation `fc9f89ca-09c4-42cb-806b-641baeb0bd35`, product **Double Black**, SKU **0057**, returned `accepted: false`, `errorCode: stock_mapping`, remaining unmapped quantity **2**. Screenshot mein local sales pending synchronization hain; local save server acceptance nahi hai.
- Code trace: `OfflinePos::synchronize()` native POS engine run karta hai; `TransactionUtil::mapPurchaseSell()` selected business/location/product/variation ki received purchase, opening-stock, purchase-transfer aur production-purchase lines allocate karta hai. Available quantity se sold, adjusted, returned aur manufacturing-used quantities deduct hoti hain. Selected lot aur enabled expiry cutoff bhi eligible lines restrict kar sakte hain.
- Error ka matlab eligible purchase allocation sale ke liye kam hai. Displayed/local `qty_available` positive hone se purchase allocation sufficient prove nahi hoti. Message ka **Quantity: 2** allocation ke baad remaining shortage hai; zaroori nahi ke original cart quantity bhi 2 ho. **OR available stock has expired** expiry-stop setting enabled hone par append hota hai; actual expired stock ka proof nahi hai.
- `OfflinePosController` is exception ko HTTP 409 mein return karta hai; surrounding database transaction rollback hoti hai aur browser entry retain hoti hai. Yeh network failure ka response nahi hai. Same allocation engine online final POS sales mein bhi use hota hai.
- Live repair se pehle queued form ka exact `location_id`, product/variation, base-unit quantity aur selected `lot_no_line_id` inspect karein. Usi business/location par `variation_location_details.qty_available` ko eligible received `purchase_lines` ke remaining quantities, allocation counters, transaction status aur expiry dates ke saath read-only compare karein. Physical stock aur existing sale mappings reconcile karke native purchase/opening-stock workflow mein verified correction karein; sirf displayed quantity badhana allocation repair nahi karta.
- Repair ke baad original saved operation ko explicitly retry karein. Browser storage clear na karein aur wahi sale dobara create na karein. Overselling enable karke ya stock checks bypass karke is report ko fix nahi kiya gaya.
- Is investigation mein repository code aur supplied live response/screenshot inspect hue hain. SKU `0057` ke live database rows, physical quantity aur exact affected location verify nahi hue; pehle documented SKU `0117`/location `20` findings is product ke liye evidence nahi hain. Production inventory ya code behavior change nahi hua; documentation-only update ke liye tests run nahi kiye gaye.

13 December follow-up: user-provided phpMyAdmin query screenshots ab business `1`, product/variation `57`, SKU `0057` ka database mismatch establish karti hain. Upar live rows unverified wali limitation in supplied results ke liye supersede hoti hai; direct live access aur physical-stock verification ab bhi nahi hui.

| Location ID | Displayed stock | Received opening-stock line | Opening quantity | Sold quantity | Remaining allocation |
| --- | --- | --- | --- | --- | --- |
| 20 | 100 | 217 (transaction 226) | 0 | 0 | 0 |
| 21 | 1 | 218 (transaction 227) | 19 | 18 | 1 |
| 22 | 100 | 219 (transaction 228) | 0 | 0 | 0 |
| 23 | 11 | 220 (transaction 229) | 15 | 4 | 11 |
| 24 | 100 | 221 (transaction 230) | 0 | 0 | 0 |

- Supplied purchase query mein sirf yeh five received opening-stock rows hain; sab ki expiry NULL aur adjustment/return/manufacturing counters zero hain. Locations 20/22/24 ka displayed 100 purchase allocation se backed nahi hai; 21/23 ke balances match karte hain. Supplied rows expiry ko is discrepancy ki wajah support nahi kartin.
- Queue ke actual `location_id` ko confirm karein. Location 20 ki sale ho to zero received allocation 2-unit mapping failure explain karti hai. Verified physical/book stock aur existing mappings inspect karne ke baad opening-stock workflow se reconcile karein; displayed 100 ko bina verification purchase quantity mein copy na karein. Original mismatch kis import/manual edit/process se bana, screenshots se establish nahi hota. Koi production correction apply nahi hui.

## Tests aur Verification

### Movable offline status box - 14 December 2026

- Offline status box ka title/header mouse ya touch se drag hota hai. Minimize button, Retry aur workspace link apne actions retain karte hain. Header Tab se focus karke arrow keys se bhi move hota hai (Shift = larger step).
- Position current browser-tab session mein saved hai aur page reload/navigation par restore hoti hai. Drag, viewport resize, minimize/expand aur changing message height par box screen bounds ke andar rehta hai; small screens par details scroll hoti hain. Offline queue/sync behavior unchanged hai.
- Worker shell **89** changed UI assets refresh karta hai. Online Ctrl+F5 ke baad header drag karke test karein. Browser storage/unsynced queue clear karne ki zaroorat nahi. Live hosting deployment is session mein nahi hua.
- **41 focused JavaScript tests passed**: five pointer/position/keyboard regressions plus readiness and worker checks. JavaScript syntax and diff checks passed; physical touch/real browser drag acceptance pending hai.

### Guest selector/customer mismatch hardening - 13 December 2026

- Reported screenshot shows empty guest selector, Walk-In Customer and server rejection `The selected customer does not match the guest booking.` This response establishes that submitted booking/customer IDs differed; the exact live request was not inspected.
- Frontend now clears stay/room hidden fields on ordinary/programmatic selector clearing, unselect, customer switch and native form reset. Native POS reset explicitly resets guest state after browser form defaults. Immediately before final, Credit, draft or quotation serialization, an empty visible selector clears stale IDs; a selected guest must match the customer, and its current selector identity supplies booking/room IDs. Mismatches block save with the cart retained. Server ownership/customer/stay validation remains enforced.
- Guest script version **2**, workspace **81**, worker shell **88**, matching dashboard asset cache **18** force updated preparation after deployment/reload. Do not clear unsynced browser storage. These code changes have not been deployed to live hosting in this session.
- **42 focused JavaScript checks passed**, including six guest-state regression cases plus existing POS-row/worker checks. Covers stale hidden IDs on walk-in checkout, valid guest linkage, programmatic clearing, customer switch, mismatch rejection and reset default restoration. Syntax and diff checks passed. Browser/live payload reproduction remains a manual check.
- Acceptance: online Ctrl+F5 after deployment; a new walk-in sale with empty guest selector must save normally. Select guest/room and verify customer changes to that guest before Credit. Reset/cancel or switch customer back to Walk-In, then verify guest selector and link clear and the next sale has no guest stay attached. Already guest-linked existing orders must retain their original stay/customer.

### Receipt product-image admin control - 13 December 2026

- Existing **Settings -> Invoice Settings -> Invoice Layouts -> Edit -> Show product image** checkbox is the per-layout control. Create/Edit now include help text explaining receipt/PDF image visibility; logo remains a separate setting.
- Shared receipt-line builder previously populated product image URL and local PDF image path even when `show_image` was disabled. Both are now null when disabled; enabled product/variation image handling is retained. Receipt templates and quotation PDF consume these same fields.
- Test: uncheck and save the layout actually assigned to the sale/location, then freshly open/reprint a receipt. Item photos should disappear; names, quantities and amounts remain. Re-enable/save and freshly reprint to restore photos. Existing downloaded PDFs do not change. No migration or database setting change is needed; this code update has not been deployed to live hosting.
- `ReceiptProductImagesTest`: **2 tests / 20 assertions passed**, isolated SQLite and a temporary image removed after each test. Covers disabled numeric/string/null settings, enabled product/variation images, local PDF path suppression and unchanged item/quantity/line total. PHP syntax and diff checks passed.

### Guest stay / POS combined billing - 13 December 2026

Implementation local working tree aur local database par ready hai; live hosting par deploy nahi hua. Targeted migration `2026_12_13_000001_add_guest_folio_links` local `127.0.0.1 / supremehotelsng` database mein applied hai. Is migration ne nullable stay/room links aur idempotent settlement receipt table add ki; existing stock, bookings, sales aur payments migrate/reassign nahi kiye.

Implemented flow:

- POS Create/Edit mein **In-house guest / room** search checked-in, confirmed, non-checked-out stays ko guest name, room number aur booking reference se find karti hai. Selecting a stay native customer select karta hai. Specific booking ID aur assigned room ID/room-number snapshot order par save hote hain; room reuse ya later room change purani charges ko doosre guest/stay mein move nahi karta. Existing linked order ka stay reassign nahi hota. Changing customer clears the selection and server customer/stay mismatch reject karta hai.
- Native Credit action unpaid order banata hai; normal POS payment paid/partial order banati hai. Dono guest bill mein appear hote hain. Charges booking mein copy nahi hotin, isliye revenue/invoice totals double nahi hote.
- Bookings list mein **Guest account / POS orders** aur POS mein **View guest bill / take payment** link hai. Account page current stay ki accommodation/booking extras aur finalized, non-suspended POS sales ke department, room snapshot, item quantities, amounts, payments aur outstanding balances dikhata hai. Paid rows explicitly labelled hain. Guest stays ka customer account shared hone ke bawajood unrelated/historical sales automatically attach nahi hotin.
- Guest account se partial/full payment aur native checkout se complete outstanding settlement supported hain. Append-only standard `TransactionPayment` records, payment references, `TransactionPaymentAdded` accounting events aur native payment-status update use hote hain. Existing paid rows dobara charge nahi hotin. Collection native Add Payment ke ledger path ki tarah hai; separate new POS cash-register sale posting is settlement action ka hissa nahi hai.
- Server business/stay locks, current bill fingerprint, payment UUID/fingerprint receipt, method/account validation aur business ownership apply karta hai. Same accepted request replay duplicate payment/checkout nahi banata. Changed bill par reload required hai. Native Add Payment same lock/current due check use karta hai. Guest POS edits aur booking edits stale payment data overwrite nahi kar sakte. Existing checkout is now checked server-side for full payment; normal form submission bookings list par redirect karti hai.
- Draft/suspended guest orders checkout block karte hain. Returns charges reduce karti hain; unresolved refunds/overpayments settle karne se pehle resolve karne hain. Booking with linked POS orders cancel/delete nahi hoti; checked-out guest order deletion blocked hai. Standard authorized return/refund workflow retained hai.
- Permissions: HMS subscription/module access; guest payment ke liye `hms.add_booking_payment`, POS dues collect karne ke liye `sell.payments`, checkout ke liye `hms.edit_booking`. First acceptance test admin se karein; phir Front Desk/cashier roles verify karein.

Online/offline boundary:

- New guest search aur combined bill payment/checkout online hain. Guest select karne ke baad offline saved POS payload stay/room IDs retain karta hai; reconnect par same native linking checks run hoti hain. Stay already checked out ho to sync rejects and queue retained rehti hai. Full offline guest directory / offline hotel checkout is change ka scope nahi hai.
- Checkout sirf server-confirmed transactions dekh sakta hai. All tills/devices ki pending offline sales pehle synchronize karein. Guest billing stock-mapping errors bypass nahi karti; SKU `0057` ka separately documented inventory mismatch ab bhi reconcile karna hai.
- Workspace version **80**, service-worker shell **87**, matching dashboard asset caches **17** hain. New guest JS worker assets mein included hai. Online Ctrl+F5 aur fresh preparation karein; unsynced browser data clear na karein.

Local manual acceptance steps:

1. Online admin login karein, POS aur Bookings pages Ctrl+F5 karein. Test services stock-disabled ya verified available stock wale use karein.
2. New test customer/guest ka confirmed booking banayein, e.g. **Test Guest / Room 205 / accommodation 80,000**, aur Check In karein. Customer ko Walk-In mein merge na karein; har guest ki separate identity honi chahiye.
3. POS mein **In-house guest / room** se Test Guest search/select karein. Room 205 aur customer confirm karke **12,000** ka bar order **Credit** par save karein. Same stay par **5,000** laundry order Credit save karein. Department actual sale location ke naam se show hota hai.
4. Same stay par **18,500** restaurant order normal POS **Cash/Pay** se fully paid save karein. Is order ko Credit par save na karein.
5. Bookings mein guest find karke **Guest account / POS orders** kholein. Expected: accommodation + three orders **115,500**, already paid **18,500**, outstanding **97,000**. Restaurant row Paid ho; room/stay IDs doosre guest se mix na hon.
6. Guest account se **10,000** partial payment save karein. Expected outstanding **87,000**. POS ke View guest bill link aur Front Desk par reload karke same balance verify karein. Ek purana tab payment ke liye use karein to changed-bill/reload rejection expected hai.
7. Booking **Check Out** kholein. Combined order table aur outstanding **87,000** aana chahiye. Full amount/method/account select karke confirm karein. Expected: guest checked out, outstanding zero, pehle paid restaurant bill double charge na ho. New POS guest search mein closed stay nahi aani chahiye.
8. Same guest ko later nayi booking ya same room ko kisi doosre guest ko assign karke verify karein: purane orders purani stay mein rahen. Cashier/Front Desk role permissions aur actual accounting reports bhi acceptance mein verify karein.

Verification record:

- **51 backend tests / 318 assertions passed**: GuestFolio + existing OfflinePos suite, isolated SQLite. Covers sums, payment preservation/partial allocation, UUID replay, native checkout endpoint replay, stale bills/order payments, rollback on second accounting event failure, business/guest/room scope, role denial, returns, pending orders, cancellation/deletion protection, native Add Payment balance guard and offline POS link/closed-stay rejection. Accounting event listeners are isolated/faked; production accounting integration is a manual acceptance step.
- **70 focused JavaScript tests passed**: POS, POS rows and worker regressions. Existing POS endpoint tests now bypass SetSessionData currency refresh because their session/currency is explicitly seeded; this does not bypass endpoint permissions or business validation.
- Read-only native fixture `tests/fixtures/guest-folio-browser.php` plus existing POS fixture; isolated Chrome `tests/browser/guest-folio.cjs` passed actual guest/room search selection, native customer linkage, form serialization, customer-switch clearing and real account view showing four charges and **97,000** due after **18,500** paid. Browser transport blocks application writes. Preview: `storage/app/guest-folio-preview.png`.
- Readiness: `php tests/fixtures/guest-folio-readiness.php` prints database host/name, installed flag and new route availability without credentials or guest data. Current local readiness flags all true.
- No real guest booking, order, stock or payment was posted by fixture/browser checks. Actual printer, concurrent MySQL sessions, live hosting and physical cashier/front-desk clicks remain acceptance checks.

Live deployment after local acceptance: deploy changed/new PHP, Blade and JS files plus migration, then run only the targeted migration and clear compiled routes/views:

```sh
php artisan migrate --path=database/migrations/2026_12_13_000001_add_guest_folio_links.php --force
php artisan route:clear
php artisan view:clear
```

Files: `app/Services/GuestFolio.php`, `Modules/Hms/Http/Controllers/GuestFolioController.php`, HMS booking controller/routes/views, POS controller/create/edit/guest partial, `public/js/guest-folio-pos.js`, native payment controller, offline POS/workspace/worker and focused tests/fixtures.

Repository mein backend tests `tests/Feature/Offline*Test.php` aur JavaScript tests `tests/offline/*.cjs` mein maujood hain.

Suggested commands, project dependencies aur test environment ready hone par:

```powershell
php artisan test --filter=Offline
node --test tests/offline/*.cjs
```

Automated results aur migration status neeche POS update section mein record hain. Browser mein actual clicks, printing aur network disconnect ka acceptance check alag se karna hai.

## POS Create Offline Update — 28 November 2026

### Is Update Mein Fix / Add Kiya Gaya

- jQuery GET parameters URL se bhi read hote hain. Product search, customer search, product-row lookup, category/subcategory, brand, location aur pagination offline adapters mein sahi parameters use karte hain.
- POS action bar mein duplicate `final_total` input remove hua hai; checkout ab ek total submit karta hai.
- Existing cash, credit, Other Pay, draft/quotation, suspended order aur cancel/cart controls existing POS calculation flow use karte hain. Sale local queue mein save hoti hai aur server confirmation par invoice/stock/payments final hote hain.
- Prepared staff referral codes, service forms aur customer reward balances offline read hote hain. Formatted zero reward amounts normal checkout ko block nahi karte.
- Weighing-scale barcode lookup downloaded SKU aur saved scale settings use karta hai.
- Quick customer local queue mein banta hai; us customer ki sale sync se pehle server customer ID resolve hoti hai.
- Quick single product native POS row template ke saath cart mein add ho sakta hai; sale sync se pehle product/variation IDs resolve hoti hain. Stock-tracked new product ka initial available stock zero hai, is liye stock rules phir bhi apply hote hain.
- POS inventory request form aur incoming stock acceptance existing inventory adapter use karte hain. Accepted stock ka server update synchronization par hota hai.
- Add Expense prepared original modal use karta hai. Expense amount, location aur payments validate hote hain aur unique operation ID ke saath synchronize hote hain.
- Register details last downloaded snapshot ke taur par dikhte hain. Register closing local queue mein save hoti hai aur us register ki pending sales/expenses confirm hone tak server close request wait karti hai. Closing queue hone ke baad nayi offline sales/expenses block hoti hain.
- Offline preparation chaar batches ke baad short pause leti hai aur isi online visit mein remaining records automatically download karti rehti hai. Network failure par retry loop nahi chalti.
- Product suggestion images ke assets preparation mein include hote hain. Current shell/workspace version `43` aur asset cache version `4` hai.

### Supporting Sync Endpoints

| Endpoint | Kaam |
| --- | --- |
| `POST /offline/pos/sync` | Sale create/update/delete |
| `POST /offline/parties/sync` | Quick customer aur directory contact operations |
| `POST /offline/catalogue/sync` | Quick product creation aur existing catalogue operations |
| `POST /offline/inventory-requests/sync` | Inventory request aur acceptance |
| `POST /offline/pos/expenses/sync` | POS expense creation |
| `POST /offline/pos/register/close` | Original user's register ko idempotently close karna |
| `POST /offline/pos/actions/sync` | Shipping, sell return, invoice token activation aur notification delivery |

### Offline Use Ka Tareeqa

1. Online login karein aur cash register open rakhein.
2. POS ko online reload karein aur status mein **Offline pages and saved data ready** ka wait karein. Sirf **Offline screen ready** ka matlab tamam products/forms ready hona nahi hai.
3. Internet disconnect karke products add karein, customer/payment select karein aur sale save karein.
4. Saved sale pending synchronization hoti hai. Recent transactions ya suspended orders se available saved entries dekhi ja sakti hain.
5. Reconnect par isi user/business se sync complete hone dein. Validation/conflict ki entry device par rehti hai; error review karein.

### Abhi Online Wale Workflows

- Sales-order conversion, recurring sales aur service-staff replacement ko naya offline adapter is update mein nahi diya gaya. POS list ka Sell Return action ab offline queue use karta hai; refund payment entry is action ka hissa nahi hai.
- Combo/modifier orders, advance-balance payments aur reward redemption existing offline validation mein online-only hain.
- Card credentials, sale attachments, image uploads aur final invoice/receipt generation online confirmation par depend karte hain. Other Pay mein supported payment method/reference save ho sakta hai; offline card authorization nahi hoti.
- Quick product opening-stock setup aur variable/combo product creation existing product limitations ke mutabiq online hain.

### Verification Record

- JavaScript suite: `tests/offline/*.cjs`.
- Backend suite: `php artisan test --filter=Offline`, isolated test database ke saath.
- Current available JavaScript suite: **182 passed, 0 failed**.
- Current POS preparation regression tests: **2 backend tests passed**. Earlier **135 backend tests** wala result previous working-tree snapshot ka tha; current complete backend suite ke liye yeh result claim nahi hai.
- `offline_operations` migration application database mein **Ran**, batch **23** report hui; koi nayi migration apply nahi ki gayi.
- Actual authenticated browser session, printer aur physical network disconnect is session mein verify nahi hue.

### Customer Not Downloaded Fix

POS page par Walk-In Customer selected hone ke bawajood uska `pos-customers` batch abhi download na hua ho to offline checkout fail ho raha tha.

- Walk-In ka limited customer snapshot ab server-rendered POS config mein diya jata hai aur page preparation par local store mein seed hota hai.
- Purane prepared POS page ke exact default customer ID/name se bhi recovery hoti hai; arbitrary customer ID ko Walk-In mein replace nahi kiya jata.
- Same account ki downloaded customer directory se missing POS customer recover ho sakta hai. Inactive, supplier-only aur doosre business ke fallback records reject hote hain.
- Online POS customer search ke verified owner headers wale responses local store mein save hote hain, taake selected customer offline checkout mein available rahe.
- Waqai missing customer par error ab reconnect/select ka actionable message deta hai aur current cart clear nahi karta.
- Customer fallback aur online lookup caching ke regression tests `tests/offline/pos.cjs` mein hain; default snapshot field whitelist backend POS tests mein verify hoti hai.

### Selected Product / Location Fix

Online-added cart ki row pehle `product_rows` cache mein hoti thi, jabke checkout `pos-products` lookup karta tha. Workspace batch adhura hone par valid cart product bhi missing report hota tha.

- Online product-row response aur native cart row mein business, product, variation, location aur actual stock ka limited snapshot add hua hai.
- Verified online response `pos-products` mein save hota hai. Agar response capture se pehle connection band ho, checkout exact matching cart metadata ya scoped `product_rows` response se record recover kar sakta hai.
- Doosri location/business ke record se recovery nahi hoti. Prepared price templates aur newer synchronized stock overwrite nahi hote.
- Purani row mein metadata bhi missing ho to product ko online dobara add karna ya full preparation complete karna zaroori hai. Validation error cart clear nahi karti.
- Latest focused POS checks: **26 JavaScript tests aur 15 backend tests passed**.

### Offline Sale Kahan Save Hoti Hai?

1. Successful offline checkout browser IndexedDB database `innfusion-offline:<application-path>` ke `queue` object store mein `pos.create` operation save karta hai. Yeh device/browser, business aur user ke scope mein hota hai.
2. Pending sale recent transactions/local POS state mein nazar aa sakti hai. Validation error aane par us attempt ka sale operation enqueue nahi hota.
3. Connection aur valid login milne par sync `/offline/pos/sync` ko request bhejta hai.
4. Existing sale engine `transactions` mein sale, `transaction_sell_lines` mein items aur applicable `transaction_payments`/register records create karta hai. `offline_operations` ledger duplicate retry ko track karta hai.
5. Matching server confirmation ke baad local queue entry remove hoti hai. Failure/conflict par entry device par rehti hai; sirf internet on hone se acceptance ki guarantee nahi hoti.

### Reconnect Par Payment Method Error Ka Fix

Local database read se confirm hua ke main hotel location mein payment account mappings hain lekin `is_enabled` flags missing hain. POS create ki general payment list cash offer karti thi, jabke sync ka location-specific helper missing flags ko disabled samajhta tha. Is se successful local sale reconnect par `Select an available payment method.` ke saath reject hoti thi.

- Shared payment helper ab legacy mappings without enable flags ko standard methods deta hai. Explicit enable/disable flags hon to unki restriction barqarar rehti hai, including all methods explicitly disabled.
- POS config mein location-wise allowed methods download hote hain. Nayi offline sale disallowed method ko enqueue se pehle reject karti hai.
- Purani `pos.create` / `pos.update` entry agar isi exact payment validation error par reject hui ho, aur uske saved methods current settings mein allowed hon, to reconnect par identical operation ID/payload ke saath ek baar recovery retry hoti hai.
- Stock errors, permission errors, genuinely disabled methods aur unknown server outcomes ko is recovery se replay nahi kiya jata.
- Queue error notification ka marker IndexedDB mein persist hota hai, taake unchanged error har refresh par dobara toast na kare. Rejected entry delete nahi hoti.
- Focused POS checks: **30 JavaScript aur 16 backend tests passed**; full-suite counts verification record mein hain.

### POS Edit Offline — `/pos/{id}/edit`

Sale `1552` ke route ke liye edit flow update hua hai; implementation tamam supported existing POS sale IDs par apply hoti hai.

- Edit page apni sale ID/version, actual selected customer aur existing product/location snapshots local store mein seed karti hai. Customer ko Walk-In se replace nahi kiya jata.
- Existing sale ki location change nahi ho sakti. Save `pos.update` operation banta hai; original target ID aur version preserve hote hain.
- Original confirmed sold quantity stock check mein account hoti hai. Doosri pending edits sirf additional quantity reserve karti hain; draft ko final karte waqt unsold draft quantity ko available stock mein add nahi kiya jata.
- Unsent repeated edits ek hi operation update karti hain. Server outcome unknown ho to edit overwrite nahi hoti; confirmed validation error ko correct kiya ja sakta hai.
- Original edit-page HTML ke tamam scripts parse hone ke baad safe snapshot capture hota hai, taake offline refresh ke liye create page ka layout use na ho.
- Numeric edit route par pending local update ho to refresh local edited form preserve karta hai, online server form se unsynced edits replace nahi karta.
- Quantity, discount, tax aur nested payment fields reload par restore hote hain. Changed customer ka default-selection field bhi restore hota hai.
- Successful sync ke returned sell-line/payment/change-return IDs local form mein rebase hote hain, taake agla edit confirmed IDs use kare.
- Existing server version badal chuki ho, sale par return ho, edit window expire ho ya original cash register close ho to backend checks apply rehte hain.
- Offline edit save ke baad existing POS redirect behavior rehta hai. Reconnect par wahi database sale update hoti hai; official invoice/stock/payments server confirmation par final hote hain.
- Focused checks: **34 JavaScript POS tests aur 17 backend POS tests passed**. Tests mein original invoice ID, repeated-update retry, stock increase/decrease, customer restore aur payment ID mapping cover hain. Actual authenticated browser par sale `1552` ko modify nahi kiya gaya.

### POS List Actions Offline — UI Unchanged

Existing dropdown, buttons, modals aur forms ka native markup use hota hai. Is update mein koi naya visible control, field, layout ya CSS add nahi hui; adapters existing requests intercept karte hain.

| Existing action | Offline behavior |
| --- | --- |
| View | Downloaded native sale-detail modal khulta hai. Local changes pending hon to existing toast batata hai ke yeh last server snapshot hai. |
| Delete | Existing `pos.delete` queue use hoti hai. Dependent shipping/invoice/notification action pehle confirm hota hai; pending return wali sale delete nahi hoti. |
| Edit Shipping | Original modal khulta hai; entered values local operation mein save aur reopen par restore hoti hain. Server par shipping fields aur activity log update hote hain. |
| View Payments | Downloaded original payment list aur available single-payment details khulti hain. Card credentials prepared views mein redact hote hain; database values change nahi hotin. |
| Sell Return | Prepared native return page offline open hota hai. Original line IDs, sold quantity, unit multiplier, original price, discount, stock aur sale/return versions recheck hote hain. Return aur stock adjustment server sync par apply hote hain. |
| Invoice URL | Existing link original modal mein available hota hai. Token missing ho to click ek stable local token queue karta hai; link server sync ke baad active hota hai. Previously prepared invoice page bhi authorized local snapshot se open ho sakta hai. |
| New Sale Notification | Original form mein email/SMS queue hote hain aur reconnect par delivery attempt hoti hai. Durable server claim automatic duplicate delivery ko rokta hai; uncertain/partial delivery online review ke liye rukti hai. WhatsApp ko connected browser se send karna hota hai. |

- Action forms aur invoice/return pages POS records ke saath prepare hote hain. Pehle online POS list reload karke complete preparation ka wait karein.
- Sale ownership, business/location access aur current action permission server par dobara check hoti hai. Own-return aur own/commission shipping permissions ka scope enforce hota hai.
- Actions existing `offline_operations` ledger use karte hain; nayi migration ki zaroorat nahi. Matching operation ID, target sale aur version ke baghair local action remove nahi hota.
- Actions ek hi sale ke pehle queued update par depend kar sakte hain. Confirmation ke baad agla action confirmed version use karta hai.
- Shipping/return pending forms refresh par preserve hote hain. Failed action ka data browser queue mein rehta hai; repeated unchanged error toast ka marker persist hota hai.
- Offline workspace page bhi POS/action adapters load karta hai, taake reconnect par wahan se queued operations synchronize ho sakein.
- New logic files: `app/Services/OfflinePosActions.php`, `app/Http/Controllers/OfflinePosActionsController.php`, `public/js/offline-pos-actions.js`.
- Dedicated adapter checks: **9 JavaScript tests passed**. Backend POS suite mein native snapshots, shipping idempotency, invoice token activation, return validation, permission isolation, payment redaction aur notification delivery claims cover hain.
- Actual user ke invoices, refunds ya notifications testing ke liye execute/send nahi kiye gaye; backend tests isolated database aur mocked delivery use karte hain. Authenticated browser disconnect/printing validation abhi pending hai.

### Sales Orders: Offline CRUD (28 November 2026)

- Routes wahi hain: `sales-order`, `sells/create?sale_type=sales_order`, `sells/{id}/edit`, existing View modal aur Delete control. Koi naya visible button, field, modal ya layout add nahi hua. Original Blade templates mein sirf data hydration ke nonvisual hooks hain.
- Online workspace preparation permitted orders, native edit/view/status forms, location products, allowed price groups aur customer reference data download karti hai. Preparation complete hone ke baad offline kaam shuru karein.
- Create aur edit IndexedDB ke account/business scoped `queue` mein `salesOrder.create` / `salesOrder.update` ke taur par save hote hain. Confirmed order snapshots `sales-order-records`, products `sales-order-products` aur acknowledgements `sales-order-results` mein rehte hain.
- List/search/filter mein local unsynced orders bhi nazar aate hain. Refresh par saved form aur products restore hote hain. Local create ko pehli confirmed sync se pehle delete karne par uski pending create cancel hoti hai.
- Reconnect par `/offline/sales-order/sync` existing native sale engine use karta hai. UUID/fingerprint ledger duplicate create/update/delete rokta hai; account, permission, location, business, line ownership aur version dobara check hote hain. Native order/line IDs confirm hone ke baad agle edit mein wahi IDs use hote hain.
- Sales Order ke liye cash register zaroori nahi. Order payment/stock movement nahi karta. Removed lines aur deleted orders par physical stock restore karne wali native bug bhi fix hui hai.
- Existing admin status form se ordered/partial/completed changes queue ho sakte hain. Status update financial sale finalize nahi karta. Pending edit ko status action se pehle synchronize karna hota hai.
- Linked/invoiced orders, nonzero payment entries, expired edit window aur changed server versions par destructive offline overwrite reject hota hai; local changes device par rehte hain. Attachments, reward redemption, recurring/combo/modifier workflows aur conversion to invoice is CRUD scope mein offline enable nahi kiye gaye.
- Dedicated coverage: **8 JavaScript tests + 9 backend tests**; native create/update/delete, missing references, uncertain retries, scoped ownership, permissions, stale versions, native view/product templates, status aur stock neutrality cover hain. Combined regression totals: **174 JS + 135 backend passed**.
- Live user ke Sales Orders testing ke liye create/update/delete nahi kiye gaye. Authenticated browser mein actual disconnect/reconnect aur printing ki manual acceptance abhi pending hai.

### POS create: verified offline product list aur input (28 November 2026)

- Scope: existing right-side product list aur `Enter Product` name/SKU/barcode input, same visible UI. Koi Blade layout, button, CSS ya field add/change nahi hua.
- Download failures fixed: native sale table `id` remove karti hai, isliye internal preparation ab explicit `_offline_transaction_id` metadata use karti hai. Reference forms apne request/layout context mein render hote hain; generic `/pos/create` context ki wajah se `header-pos.blade.php:169` ka null-count error avoid hota hai.
- POS products aur customers pehle independent batches mein persist hote hain. Open register ki location ke products pehle download hote hain. Unrelated sale/action preparation catalogue ko block nahi karti.
- Unavailable remote fonts aur product images catalogue preparation ko fail nahi karte. Required local JavaScript/CSS files ab bhi required hain. Shell readiness hardcoded `v31` ke bajaye installed application shell check karti hai.
- **Actual Chrome check passed**, isolated `storage/app/offline-pos-browser-check` profile mein native Blade POS screen, native JS, real IndexedDB aur service worker use huay. Network page aur worker dono par offline kiya gaya: first refresh par **20 tiles**, SKU search se cart insert, second refresh par product-name search se cart insert, third refresh par native product pagination/tile click se cart insert. **Zero browser runtime errors**.
- Browser fixture live database se read-only native templates aur representative **60 product/location records + 100 customers** use karti hai; session/data endpoints test transport se supply hote hain. User ki login cookies/browser data use/clear nahi huay. Koi sale/payment/stock write ya notification execute nahi hui. Isolated browser profile aur generated fixture test ke baad delete hote hain.
- Repeatable manual check: `php tests/fixtures/offline-pos-browser.php`, dedicated Chrome with `--headless=new --no-sandbox --enable-automation --remote-debugging-port=9335 --user-data-dir=<workspace>/storage/app/offline-pos-browser-check`, then `node tests/browser/pos-refresh.cjs`. Harness profile verify kiye baghair storage clear nahi karti.
- Latest checks: **168 JS tests**, **2 focused backend preparation tests**, and above **Chrome integration check passed**. Existing broader backend fixtures mein currency-table mismatch is task mein modify nahi kiya gaya.
- User ke current device par naye scripts aur products download karne ke liye ek online POS reload/preparation zaroori hai. Actual user profile par manual acceptance abhi separate hai.

### Offline stock validation: clearer errors (28 November 2026)

- Current live read-only check at location `20`: **195 stock-tracked catalogue entries**, **155 zero/negative stock**, **40 positive stock**; business overselling disabled. These counts do not identify the user's selected product or its local pending queue.
- Generic insufficient-stock message ab exact product/SKU, required base quantity, downloaded stock, other pending sales ka reserved quantity aur current sale ke liye available quantity show karta hai. Cart preserve hota hai aur rejected sale queue nahi hoti.
- Serialized `enable_stock: "0"` ko boolean truthy samajh kar stock check karne ka edge case normalize hua. Stock-enabled products ki reservation/stock checks bypass nahi hui.
- New zero-stock and stock-disabled regressions passed; existing pending-sale test now also verifies exact quantity breakdown. **170 JavaScript tests passed**. Exact affected product ki naam/SKU/quantity user se pending hai; user's actual IndexedDB/pending queue directly inspect nahi hui.

### Sell return offline aur purchase-allocation conflict (29 November 2026)

- Online visited native POS return form ab scoped `pos-records` mein original markup/return version ke saath capture hoti hai. Naye confirmed offline POS sale ke sync response mein bhi native return form prepare hoti hai. Isliye sale-list batch complete hone par hi depend nahi karna parta. Koi visible UI control/layout change nahi hua.
- Isolated Chrome check passed: `sell-return/add/1561` network-offline mode mein open hua, transaction identity verify hui aur refresh par native form restore hua. Refund submit nahi kiya gaya. POS refresh, SKU/name search, pagination aur tile cart insertion regressions bhi passed. Chrome ka ek nonblocking audio-autoplay warning separate record hua; functional JavaScript errors zero thay.
- Live read-only diagnosis, SKU `0117`, variation `117`, location `20`: displayed quantity **10**, received opening-stock purchase line **495** quantity **0**, allocated quantity **0**, available purchase allocation **0**. Log stacktrace POS `store` -> `mapPurchaseSell` se hai, return save se nahi. Yeh physical-stock vs opening-stock inconsistency code bypass se solve nahi ki gayi.
- PurchaseSellMismatch ab offline sync endpoint se HTTP **409**, `errorCode: stock_mapping` return karta hai. Sale queue mein rehti hai; automatic repeated retry skip hoti hai. Stock/purchase mapping repair ke baad same operation explicitly retry ho sakti hai.
- New backend regressions **2 passed**: mismatch par sale/payment/register/ledger rollback, aur confirmed POS sale ke response mein original return form/version. Combined JS suite **173 passed**; online return capture aur client mapping-conflict preservation included.
- Actual physical quantity user se pending hai. Inventory, opening-stock, payments ya refunds mein production writes nahi ki gayin. Stock records ko correct karna aur rejected sale ko successfully synchronize karna abhi is confirmation par depend karta hai.

### Direct draft create offline (29 November 2026)

- Exact existing route `sells/create?status=draft` native Blade template use karti hai; koi visible control/layout change nahi. `direct_sell.access` permission required hai. Quotations, Sales Orders aur final sales is adapter mein capture nahi hote.
- Draft-specific `draft-products` rows direct-sale price/discount permissions se prepare hoti hain; customers scoped `pos-customers` se read hote hain. Product name/SKU search aur native product-row insertion offline work karte hain.
- `draft.create` operation IndexedDB queue mein save hoti hai. Same form par unattempted save update hota hai; unknown outcomes editable nahi; acknowledged form ko dobara submit karke duplicate draft nahi banta. Refresh ke baad saved operation queue mein rehti hai.
- Reconnect endpoint `/offline/drafts/sync` native sale engine ko `type=sell`, `status=draft`, `is_direct_sale=1` ke saath use karta hai. Cash register required nahi, physical stock deduct nahi hota, hidden payment defaults post nahi hote. UUID/fingerprint ledger duplicate sync rokta hai; scope, permission, products, totals aur customer server par revalidate hote hain.
- Card credentials/files aur unsupported recurring/reward/order-conversion options online save require karte hain. Yeh addition draft **create** aur sync ke liye hai; existing draft list/edit/finalization ka naya offline CRUD claim nahi.
- Workspace module count ki validated bound 32 hai (authorized module allowlist still enforced). Draft collection preparation 7-second workspace pacing aur 429 cooldown reuse karti hai. Asset cache v4 updated native `pos.js` ke draft row dispatch ko prepare karti hai.
- Tests: **4 dedicated JS draft tests**, full available **178 JS passed**, **2 focused backend native draft tests passed**. Native engine duplicate acknowledgement, zero stock/register/payment effects aur final/card rejection cover hain.
- Isolated Chrome native screen check passed: offline draft route open, product search/cart insertion, native submit local save aur page refresh ke baad queued draft present. Koi production draft/payment/stock write nahi hua; browser test session/backend transport fixtures use karta hai. Existing POS/return browser regression bhi pass hui; nonblocking Chrome audio warnings separately counted hain.
- Online reload/preparation once required hai. Successful synchronization ke baad draft normal online draft listing mein native record ke taur par available hota hai.

### Direct draft page opening fallback (29 November 2026)

- Online visited `sells/create?status=draft` apna scoped native HTML `draft-pages` mein capture karti hai. Page mein nonvisual draft config embedded hai, isliye full workspace template bundle available na hone par bhi previously visited page offline open ho sakti hai.
- Service worker authenticated owner-header response ko bhi isi dedicated collection mein save karta hai. CSRF aur payment credentials snapshot se strip hote hain. Account scope/expiry checks unchanged hain; koi naya visible control nahi.
- Browser integration check passed after deliberately removing `workspace/templates` from the isolated profile: native draft page loaded offline from its own snapshot. Existing product search/save/refresh tests also passed; zero functional JS errors, two nonblocking audio-autoplay warnings.
- Combined JS tests **179 passed**. New regression verifies snapshot token redaction and page-config save without the workspace bundle. Product/customer datasets still need their own preparation; page fallback missing reference data invent nahi karti.
- Updated code ko download karne aur snapshot banane ke liye exact draft route ek baar online open/reload karein; phir normal offline refresh karein. User's everyday browser storage test mein clear nahi hui.

### Draft search preparation scheduling (29 November 2026)

- Active draft page ab `drafts/products` aur `drafts/customers` pehle download karti hai; POS ka poora catalogue pehle complete hone ka wait nahi. Existing 7-second pacing aur 429 cooldown unchanged hain.
- Doosre tab ke workspace lock busy hone par preparation silently skip nahi hoti; 7 seconds baad dobara lock try hota hai, bina duplicate API request ke.
- Empty/unprepared location dataset par search explicit preparation error deti hai; unmatched search term par normal empty results. Name/SKU/variation matching supported hai. Missing data ko fake products ya incompatible POS product rows se replace nahi kiya gaya.
- New search, draft-first priority aur busy-tab retry regressions passed. Full available JS suite **182 passed**. User browser ka actual downloaded dataset directly inspect nahi hua; product data download ke liye draft route online open rehna zaroori hai.

### Browser Acceptance Checklist

- [ ] Online login ke baad workspace aur required data preparation complete ho.
- [ ] Network disconnect karke prepared modules open aur refresh ho sakein.
- [ ] Supported create/update/delete aur inventory workflow actions local queue mein save hon.
- [ ] Reload ke baad unsynced changes device par available hon.
- [ ] Reconnect par changes server par ek hi martaba apply hon.
- [ ] Validation error aur server conflict mein local entry available rahe aur resolution flow verify ho.
- [ ] Logout, account switch aur offline expiry mein access checks verify hon.
- [ ] Multiple tabs se duplicate sync na ho.
- [ ] POS register change/closure aur product image limitation ka flow verify ho.

### Drafts list, View and Delete offline (29 November 2026)

- `sells/drafts` uses the original `sale_pos.draft` page, DataTable, filters and action menu. No visible UI additions or layout changes. Workspace revision/shell v44 and asset cache v5 prepare this page and `draft-records` for offline navigation and refresh.
- Downloaded drafts are scoped to business, permitted locations and draft view-all/view-own permissions. Native `SellController.show` HTML supplies View. Pending device drafts overlay the same table after refresh; their View reuses the existing native modal and direct-draft product detail rows. Dates from the native form are normalized for filtering/sorting.
- Deleting an unattempted local draft removes its queued create. Attempted saves with uncertain outcomes require confirmation first. Downloaded draft deletions queue as `draft.delete`, hide locally, then synchronize through `/offline/drafts/sync`.
- Server deletion rechecks active account, draft view/delete permissions, business/location/ownership, type/status and exact record version under a transaction lock. Native `TransactionUtil.deleteSale` applies deletion without restoring draft stock. UUID/fingerprint ledger makes retries idempotent. Paid drafts and quotations require online review.
- Existing Edit/Print/Convert actions are preserved; this addition covers the requested list, View and Delete only. One online visit with workspace/data preparation is required before offline use.
- Verification: **184 JavaScript tests passed**, **5 focused backend draft tests passed**. Isolated Chrome passed native list opening/refresh, local and downloaded draft View, local cancellation and downloaded delete queuing, with zero functional runtime errors. Existing POS create/search/refresh, return form and draft create regressions also passed. No production draft deletion, sale, payment, refund or stock writes were performed by these browser checks.

### Quotation create offline (30 November 2026)

- Exact route `sells/create?status=quotation` now uses its original native page offline, including refresh. Prepared workspace templates and the account-scoped visited-page snapshot both support this route. No visible UI changes. Shell/workspace v45 and asset cache v6 refresh the required scripts.
- Product/customer lookup and native row insertion reuse prepared direct-sale `draft-products` and `pos-customers`. Opening a quotation online prioritizes these downloads. Online preparation is required before offline use.
- Submit stores a distinct `quotation.create` operation with `status=quotation`. Repeated unattempted saves update the same operation; uncertain outcomes cannot be changed and matching confirmations prevent duplicate submission. Queue survives refresh. Files, card credentials and unsupported recurring/reward options still require online handling.
- Reconnect replays through the existing `/offline/drafts/sync` adapter. Server verifies active account/business, direct sale access, document status, customer/location/products and totals. The native engine sets database `status=draft`, `sub_status=quotation`, `is_quotation=1`; acknowledgement checks all quotation flags. No register, stock deduction or payment posting. UUID/fingerprint ledger makes successful replay idempotent.
- Verified: **31 relevant JS checks passed**, **2 backend quotation tests passed (16 assertions)**. Isolated Chrome passed actual native quotation offline open, product search/cart, submit and refresh with queue retained; zero functional runtime errors. Existing native POS/draft/list/return browser regressions passed too. No production quotations/sales/payments/stock writes were made by verification.
- Broader legacy JS run also encountered the existing workspace test expecting no persisted records after a failed request; current request pacing persists `workspace/request-slot`. That unrelated assertion was not changed for this addition.
- Scope is quotation create/page availability/sync. Offline quotation list/edit/conversion is not introduced here.

### Quotation list, View, Edit, Proforma and Delete (30 November 2026)

- `sells/quotations` now prepares the original native list/table, filters and action menu for offline opening and refresh. Downloaded records and pending local quotations appear in this same table. Native View HTML and native product detail rows are reused, with no visible UI additions.
- Direct-sale quotations retain `sells/{id}/edit`; POS quotations retain `pos/{id}/edit` and their original POS form/button. Pending edits and new local quotation edits survive refresh. The native POS Quotation button sends `status=quotation` separately from its form; the adapter preserves this contract and rejects final-sale requests in this quotation queue.
- `quotation.update`, `quotation.convert` and `quotation.delete` replay through the scoped idempotent sync endpoint. Actions recheck quotation permissions, view-own/view-all ownership, business/location, exact version, document status and payment/return restrictions. Edit also keeps the native edit-period and direct/POS permission checks. Draft stock and register/payment balances are not posted.
- An unsent create/update can be converted atomically while retaining its form changes; an uncertain attempted operation cannot be rewritten. Delete cancels an unsent create or queues deletion for an existing record. Acknowledgements must match operation, target and expected document type. Deleted or converted quotation edit routes cannot resurrect stale cached pages.
- Existing active quotation lines may remain after their product loses its location assignment: this exception requires the exact existing sell-line ID/product/variation on an owned draft quotation. New unassigned lines and other sale flows keep the original location validation. Native line-specific view templates support these existing rows without broadening product search/catalogue access.
- Investigation found confirmed record `#1575` still in the database with `sub_status=proforma`, `is_quotation=1` and transaction date `2026-12-04`. The native quotation table filters `sub_status=quotation`; conversion therefore removes the record from this list. Offline conversion follows the same behavior.
- Workspace/shell **v46**, asset cache **v7** and the scoped `quotation-records` collection prepare the new paths. An online preparation visit is required before offline use. Existing edit limits and active product/unit validation still apply.
- Verification: **72 relevant JS checks passed**, **11 backend quotation tests passed (80 assertions)**. Isolated Chrome passed quotation list/refresh/View, local edit, existing POS quotation button save and edit refresh, View after editing unassigned existing lines, proforma conversion and delete queuing. Existing POS create/search/return and drafts regressions also passed, with **zero functional runtime errors**. Native media autoplay warnings were recorded separately. No production quotations, sales, payments, refunds or stock were written by these checks.

### Discounts CRUD offline (1 December 2026)

- Existing `discount` list, Add/Edit modals, product Select2 search, Delete, Reactivate and Deactivate Selected now use the offline store/queue. Native templates, table columns, buttons, confirmation dialogs and date widgets are retained; no visible UI controls or layout changes.
- Workspace/shell **v47** and asset cache **v8** prepare `discount-records` and a lightweight `discount-products` variation catalogue. Visiting Discounts prioritizes these two downloads. The visited native page can also reopen from its scoped snapshot after refresh.
- Forms retain variation IDs or brand/category targeting, assigned location, selling price group, priority, fixed/percentage amount, start/end dates, customer-group applicability and active status. Product-specific targets clear brand/category targeting. Native locale date/number formats and existing product variation types are supported.
- `discount.create/update/delete/status` replay through `/offline/discount/sync`. The server rechecks active user/business, `discount.access`, assigned location, business-owned reference IDs, selling price group permission, dates, amounts and exact discount/pivot version. Business-row locking and operation UUID/fingerprint receipts prevent duplicate replay. Delete detaches variation links and removes the native campaign record.
- Pending changes survive refresh, unattempted edits/status changes merge into their existing operation, and deleting an unsent local campaign cancels its create. Acknowledged local IDs resolve to server IDs before subsequent edits. Uncertain attempted writes are retained for confirmation; validation/conflict failures do not discard the saved request. Selected deactivation queues individual versioned changes; 429 responses persist a cooldown and schedule retry instead of continuing to flood the API.
- Native online table metadata is encoded so Unicode and HTML-special names remain exact when cached, while visible names/product labels are escaped. This avoids both display injection and double-escaped form values.
- This is discount **campaign management**. Existing cached offline POS price rows are not recalculated by these CRUD changes; normal POS pricing uses server-confirmed campaign data. No historical sales, stock or payment records are rewritten by this adapter.
- Verification: **70 relevant JS checks passed**, **10 backend tests passed (69 assertions)**. Isolated Chrome passed the actual native list/refresh, modal Add/Edit, product search and selection, bulk deactivation/reactivation, queued refresh persistence, and create/delete acknowledgement through the real sync manager. Browser writes were intercepted by the test transport; real discount/pivot/idempotency writes were tested in isolated SQLite. **Zero functional browser runtime errors**; existing native audio autoplay warnings were recorded separately. No production campaigns or financial records were changed by verification.

## Handover Status

Current working tree mein offline-related existing files ki modifications aur naye untracked files dono maujood hain. POS create aur supporting flows ki implementation aur automated verification maujood hain. Browser checklist aur upar diye gaye online-only workflows ko release review mein madde nazar rakhna hai.

## Purchases Offline Update - 2 December 2026

- `/purchases`, `/purchase-order`, `/purchase-requisition` aur in ke `/create` pages online workspace preparation mein download hote hain. Har page ko alag online visit karna zaroori nahi; preparation complete hona zaroori hai.
- Existing Blade forms aur purchase calculation scripts use hote hain. Downloaded supplier/product search, native purchase rows aur location-wise low-stock requisition products offline available hain. Requisition brand/category filters prepared product rows use karte hain.
- New entries `purchase.create` operations ke taur par scoped IndexedDB queue mein save hoti hain. Pending list ka View / edit exact saved form dobara kholta hai, including while connected. Never-sent entries aur confirmed validation failures correct kiye ja sakte hain; uncertain server outcomes overwrite nahi hote.
- `POST /offline/purchases/sync` same account, current create permission, module settings, subscription, supplier, product, tax/unit aur assigned location dobara validate karta hai. Native purchase/order/requisition store engine server par run hota hai. Business lock aur `offline_operations` fingerprint retry par duplicate creation rokte hain.
- Purchase stock/accounting aur shared order/request state server acceptance ke baad confirm hote hain. Sirf matching operation confirmation queue remove karti hai; failures device par rehte hain. Accepted reference local result mein rehti hai jab tak downloaded list refresh ho.
- Scope new standalone entries hai. Existing confirmed records ke edit/delete, order-to-purchase/requisition-to-order linked conversions, payments, attachments aur approval/status actions online hain. Offline list mein confirmed records ke remote mutation controls expose nahi hote. Quick supplier/product creation existing directory/catalogue workflow ka separate scope hai.
- Initial online login, offline session expiry (8 hours), Web Locks, account/location isolation aur MD ke existing storage rules apply rehte hain. Shell/workspace version 48 aur asset cache version 9 hai.

### Verification

- `php artisan test --filter='OfflinePurchasesTest|OfflineWorkspaceTest'`: 10 passed; isolated SQLite in-memory database. Purchase endpoint tests native engines ko stub karte hain; actual stock/accounting posting browser end-to-end test ka substitute nahi hain.
- `node --test tests/offline/purchases.cjs tests/offline/products-worker.cjs`: 29 passed. Covers native page opening, unvisited forms, saved-form reopening, account isolation, product/location identities, repeated local saves and matching sync acceptance.
- Full JavaScript suite: 203 passed, 1 existing failure in `tests/offline/workspace.cjs:55`. Failed-download test expects an empty store although preparation persists its request cooldown metadata. Same failure reproduced with HEAD's original `offline-workspace.js`; unrelated production request pacing was not changed.
- PHP and JavaScript syntax checks passed. Authenticated browser clicks, physical disconnect/reconnect aur actual purchase accounting/stock posting is session mein verify nahi hue.

### Use

1. Online login ke baad reload karein aur **Offline pages and saved data ready** ka wait karein.
2. Offline mode mein Purchases / Purchase Orders / Purchase Requisitions ka list ya Add page kholein.
3. Downloaded data se form fill karke save karein; pending entry isi device par rehti hai.
4. Valid same-account online session par synchronization hone dein. Server rejection ho to pending form/error review karein; approval/payment/upload ke liye online workflow use karein.
### Purchase search / Add New Inventory fixes - 2 December 2026

- Purchase page ki preparation ab purchase products/suppliers/requisition references ko unrelated POS batches se pehle download karti hai. Empty ya incomplete local catalogue par misleading no-products result ke bajaye preparation ka actionable message milta hai.
- Add New Inventory (native Quick Add Product modal) ka Save handler namespace ke saath replace hota hai aur clicked button ka current form use karta hai. Removed previous modal ki unit/name selection dobara read nahi hoti. Successful offline save ke baad undefined `formDataObj` reference bhi remove hua.
- Nayi offline inventory base-unit ke prepared native purchase row se foran purchase table mein add hoti hai aur offline search mein milti hai. Local IDs aur product-create operation ka link browser mein persist hota hai. Purchase sync product ki confirmed server product/variation IDs ka intezar karti hai; unresolved dependency purchase ko device se delete nahi karti.
- Workspace/shell v49 aur assets v10 purane prepared modal/scripts ko refresh karte hain. Online reload aur offline preparation complete karna zaroori hai; browser data/unsynced queue clear nahi karni.
- Read-only native fixture: `tests/fixtures/offline-purchases-browser.php`. Isolated Chrome: `tests/browser/purchases.cjs`. Actual native product autocomplete/add, repeated modal unit selection/save, new local inventory search/add, purchase queuing aur inventory-sync dependency passed. Production writes browser transport se blocked the; product/purchase stock ya accounting records create nahi hue. Existing TinyMCE icon-loading console warnings remain.
- Latest focused checks: 39 purchase/product/worker JavaScript tests, 1 purchase preparation priority test, 10 backend purchase/workspace tests passed. Prior full-suite failed-download cooldown-metadata assertion remains the previously documented baseline issue.
### Offline purchase payments - 3 December 2026

- Purchase create ki zero-payment restriction remove hui. Partial/full payments aur multiple payment rows, method, account, note, paid-on date aur non-sensitive references ab purchase ke saath local queue aur saved native form mein preserve hote hain.
- Reconnect par native `createOrUpdatePaymentLines` same purchase transaction mein payments post karta hai; native payment status calculation paid/partial/due confirm karti hai. Operation UUID/fingerprint aur business lock payment retries ko duplicate records banane se rokte hain. Matching response local confirmed payment status bhi rakhti hai.
- Server location-specific current payment methods, finite non-negative amounts, business-owned open accounts, new-payment identity aur aggregate supplier advance balance validate karta hai. Existing payment IDs/refunds, card credentials aur order/requisition payment posting reject hote hain. Pending errors purchase ko device par retain karti hain.
- Payment amounts native main-currency number format use karte hain, purchase-line currency parsing se alag. Server account and current advance-balance checks final hain. Card authorization/credentials offline scope ka hissa nahi.
- Workspace/shell v50, assets v11. Online reload aur preparation update chahiye; unsynced browser data clear nahi karna.
- Verification: 13 backend purchase/workspace tests and 31 purchase/worker JavaScript checks passed. Isolated SQLite uses native payment-row posting and payment status calculation for partial/full and split cash/bank payments; duplicate replay records remain single. Accounting event listeners are faked in these isolated endpoint tests. Isolated Chrome verified a nonzero payment in both the queued purchase payload and saved native form snapshot; no production financial records were written.
- Earlier purchase sections ke payments-online-only notes is update se supersede hote hain. Existing confirmed purchase editing, attachments aur linked conversions ka previous scope unchanged hai.
### Stock Transfers offline - 3 December 2026

- `/stock-transfers`, `/stock-transfers/create` aur prepared existing/local `/stock-transfers/{id}` View URLs offline khulte hain. Initial online workspace preparation reusable native pages, existing records aur assigned-source product rows download karti hai; Create ko pehle individually visit karna zaroori nahi.
- Native autocomplete, unit/lot/quantity/price rows, Save, View modal aur Delete confirmation retained hain. Offline Save ke baad normal `/stock-transfers` list redirect hota hai. Pending create list/View mein visible rehti hai; direct View close list par return karta hai. Confirmed local links server IDs par resolve hote hain.
- Current transfer page products ko unrelated POS batches se pehle prepare karti hai. Source-wise stock, product/variation identity aur native row indexes retained hain. Completed pending transfers local source availability reserve karti hain; new destination stock server acceptance se pehle available assume nahi hota.
- `transfer.create` / `transfer.delete` scoped queue operations `POST /offline/stock-transfers/sync` use karti hain. Current identity, module/create/delete permission, subscription, both business-owned assigned locations, product/location, units/multipliers, positive quantities, lot availability aur aggregate current source stock server par validate hote hain. Totals server recalculate karta hai. Native engine paired sell/purchase transfers aur stock movements create karta hai.
- Existing deletion record/line/mapping version aur allowed edit period check karti hai. Used, adjusted, returned/manufactured stock ya insufficient destination stock wali reversal reject hoti hai aur queue retained rehti hai. Never-sent local create ko delete karne se sirf uski local queue cancel hoti hai; uncertain creates delete/overwrite nahi hotin.
- Business lock, operation UUID/fingerprint aur matching response duplicate creation/reversal rokte hain. Confirmed stock source/destination transfer catalogue ko update karti hai; older retry newer stock confirmation overwrite nahi karti. Unsent/failed entries browser mein remain karti hain.
- Native delete source mappings ab har purchase lot ki mapped quantity decrement karti hain aur actually transferred quantity once reverse karti hain. Unmapped completed transfers bhi actual moved stock reverse karte hain. Duplicate pre-transaction delete event remove hua; source/target reads business scoped hain.
- Scope create/list/View/delete hai. Edit/status transitions aur dedicated invoice generation existing online workflows hain. Local stock last snapshot aur pending reservations par depend karta hai; final server stock checks authoritative rehte hain.
- Workspace/shell v51 aur assets v12. Online reload aur **Offline pages and saved data ready** complete hone dein; pending browser data clear na karein.

Verification:

- 20 combined backend purchase/transfer/workspace tests passed in isolated SQLite. Transfer tests cover native paired create confirmation (selected utility seams stubbed), native delete/reversal, split-lot reversal, duplicate replay, recalculated units/totals, stock limits, business/location scope and consumed/version-conflict rejection.
- 82 relevant JavaScript transfer/purchase/inventory/POS/worker tests plus 2 module-preparation priority checks passed. Covers local create/View/delete, pending stock reservation, immutable uncertain operations, matching acceptance, alias mapping, cache authorization and confirmed stock freshness.
- Read-only fixture `tests/fixtures/offline-transfers-browser.php` and isolated Chrome check `tests/browser/stock-transfers.cjs` passed native list → unvisited offline Create → product search/add → Save redirect → pending list/View/direct View → Delete. Existing server transfer deletion queued with its version. Browser server writes were blocked; production stock/transactions were not changed. PHP/JS syntax and diff checks passed.
### Stock Adjustments offline - 3 December 2026

- `/stock-adjustments`, `/stock-adjustments/create` aur prepared existing/local `/stock-adjustments/{id}` View URLs offline khulte hain. Current page adjustment product catalogue ko unrelated POS downloads se pehle prepare karti hai. Reusable native forms aur assets preparation mein download hote hain; har Add page ko individually online visit karna zaroori nahi.
- Original product autocomplete, lot/quantity/price rows, normal/abnormal adjustment type, recovered amount, notes, View modal aur Delete confirmation use hote hain. Offline Save locally queue hota hai aur normal adjustments list par redirect karta hai. Pending adjustment list/View/direct View mein visible rehti hai; direct View close list par return karta hai.
- `adjustment.create/delete` operations `/offline/stock-adjustments/sync` par replay hoti hain. Server active identity/business, enabled module, permission, assigned location, owned active stock-tracked product/variation, base-unit whole-number rules, lot availability aur aggregate current stock validate karta hai. Total server recalculate karta hai; native engine stock reduce karta hai aur adjustment/purchase mapping events retain karta hai.
- Delete latest record/line/mapping fingerprint verify karke native quantity and purchase-adjustment mapping reversal karta hai. Never-sent local create delete uski local queue cancel karti hai. Attempted uncertain creates overwrite/delete nahi hote; conflicts/errors local data retain karte hain. Business lock + operation UUID/fingerprint duplicate deduction/reversal prevent karte hain. Native destroy query business scoped hai.
- Pending completed transfers aur adjustments shared source reservations mein count hote hain. Server confirmations both transfer/adjustment catalogues ke stocks update karti hain; older retry newer confirmed quantity overwrite nahi karti. Zero-stock assigned locations ke native row templates bhi prepare hote hain, taake confirmed stock restoration/incoming transfer ke baad existing prepared product add ho sake.
- Workspace/shell v52 aur assets v13. Initial online reload aur **Offline pages and saved data ready** required hai. Browser storage/unsynced queue clear na karein. Local quantities saved snapshots hain; final stock and accounting changes server confirmation par hote hain.
- Verification: 25 combined backend purchase/adjustment/transfer/workspace tests passed in isolated SQLite; native adjustment create/delete and lot-mapping reversal tested with selected utility/event seams isolated. 90 relevant JavaScript module/worker checks plus 3 preparation priority checks passed.
- Read-only fixture `tests/fixtures/offline-adjustments-browser.php` and isolated Chrome check `tests/browser/stock-adjustments.cjs` passed native list → unvisited offline Create → product search/add → Save redirect → list/View/direct View → Delete, including an existing record's versioned delete queue. Production server writes were blocked; production stock/adjustment records were not changed. Syntax and diff checks passed.

### Expenses offline - 3 December 2026

- `/expenses`, `/expenses/create`, aur downloaded existing/local `/expenses/{id}` and `/expenses/{id}/edit` offline khulte hain. Native forms, lookup options, edit assets aur record snapshots workspace preparation mein download hote hain. Create ko individually online visit karna zaroori nahi. Expense page apne records unrelated POS batches se pehle prepare karti hai.
- Native expense form mein product lines nahi hotin. Location, category/subcategory, employee, contact, tax, payment method/account options available hain. Dynamic subcategories local references se milti hain. List mein date/search/field filters, signed refund totals aur native footer attributes retained hain.
- Offline Save/Update local queue persist karke `/expenses` par redirect karta hai. Local View, direct View URL, Edit aur native Delete confirmation available hain. Direct View close list par return karta hai. Unsent local edit original create/payment payload merge karta hai; unsent local create delete sirf queue cancel karta hai. Existing unsent update delete mein original version preserve karta hai. Attempted uncertain operations immutable hain.
- `expense.create/update/delete` dedicated `/offline/expenses/sync` endpoint use karti hain. Active identity, business, subscription, module/action permissions, ownership/assigned locations, category relationships, employee/contact/tax ownership, amount, payment methods/accounts aur reference uniqueness server par recheck hote hain. Receipt UUID/fingerprint aur business lock duplicate financial posting/deletion prevent karte hain.
- Native ExpenseController/TransactionUtil engine creates, payments, edit and deletion perform karta hai. Standard expense create POS cash-register payment path use nahi karta. Existing edit existing payments/type preserve karta hai aur total paid se kam nahi ho sakta; paid expense ka location/payee change reject hota hai. Empty tax selection ab old tax clear karti hai. Recurring schedule and expense refunds supported hain; refunds recurring nahi ho sakte. Attachments online select/upload karni hain; credentials offline persist nahi hote.
- Update/delete version expense, payments, cash-register/account transactions aur recurring children cover karta hai. Changed record/payment ya closed original register operation ko conflict deta hai aur saved queue retain hoti hai. Native previously empty Expense View ab scoped expense-specific details/payment view hai.
- Workspace/shell v53, assets v14. Online reload ke baad **Offline pages and saved data ready** complete hone dein. Unsynced browser storage clear na karein; server confirmation final hai.
- Verification: 31 combined backend expense/purchase/adjustment/transfer/workspace tests, 97 relevant JavaScript module/worker tests aur 4 preparation priority checks passed. Expense endpoint tests native payment posting, edit/payment preservation/tax clearing, deletion, duplicate replay, scope, validation, recurring/refund and changed-payment/closed-register conflicts cover karte hain. Accounting event listeners isolated/faked hain.
- Read-only fixture `tests/fixtures/offline-expenses-browser.php` aur isolated Chrome `tests/browser/expenses.cjs` passed unvisited offline create, lookups, Save redirect, list/View/direct View, local and existing record edit, native Delete and reload persistence. Browser server writes blocked the; production expense/payment/accounting records change nahi hue. Existing full-suite workspace cooldown-metadata assertion remains the previously documented baseline issue.

### Expenses dropdown payments offline - 3 December 2026

- Expenses action dropdown ke **Add Payment** aur **View Payments** native modals offline available hain. `/payments/{expense-id}` aur `/payments/add_payment/{expense-id}` direct offline URLs bhi scoped expense list shell mein respective modal open karte hain. Close expenses list par return karta hai; Save payment locally persist karke `/expenses` redirect karta hai.
- Payment methods, accounts, location defaults, current date, remaining balance aur saved payment references/notes local data se milte hain. View Payments downloaded aur pending payment rows, paid amount aur remaining due show karta hai; pending payments clearly labelled hain. Expense/payment forms mein product lines nahi hotin.
- Unsent local expense ke additional payments original `expense.create` mein merge hote hain. Existing expense ke payments dedicated `expense.payment` operation use karte hain; multiple never-sent additions original version ke saath aggregate hoti hain. Same form ka repeat submit duplicate payment append nahi karta. Matching confirmation milne ke baad still-present queue item dobara local paid amount mein count nahi hota.
- Native TransactionPaymentController.store payment references, status and events post karta hai. Current identity, expense permission/ownership/location, version, remaining balance, method/open business account, positive amounts and closed original register server par check hote hain. Business lock and receipt UUID/fingerprint retries ko duplicate posting se rokte hain. Split batch ki ek payment fail ho to poori batch rollback hoti hai. Accounting listeners isolated endpoint tests mein faked hain.
- Attempted uncertain expense actions pehle confirm karni hain. Existing expense ka unsent edit pehle sync karna hai before adding a separate payment; pending separate payments pehle sync karni hain before editing the expense. Document upload connected flow mein hai; card credentials offline save nahi hote. Errors/conflicts saved queue retain karte hain.
- Incomplete v54 preparation mein workspace/worker asset-cache mismatch mila aur fix hua. Workspace/shell **v55**, matching assets **v16** fresh preparation force karte hain. Online Ctrl+F5 ke baad **Offline pages and saved data ready** hone dein; unsynced browser storage clear na karein.
- Verification: **35** combined backend expense/purchase/adjustment/transfer/workspace tests, **103** focused JavaScript module/worker checks and **4** preparation priority checks passed. Payment coverage includes split posting/idempotency, overpayment/permission/account/credential/version/register rejection, full-batch rollback, local-create merge, pending balances, receipt double-count prevention and direct-page authorization.
- Isolated Chrome `tests/browser/expense-payments.cjs` verifies native dropdown Add/View, local-create payment merge, existing versioned payment queue, remaining balance, direct offline payment URLs, save/close redirects and reload persistence. Production writes are blocked by the browser test transport; no production expense/payment records are posted.
