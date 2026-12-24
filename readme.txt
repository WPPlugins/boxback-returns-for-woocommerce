=== Boxback Returns for WooCommerce ===
Contributors: osherfreeman
Tags: returns, rma, refunds, store credit, returns portal
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Returns portal, RMA numbers, one-click refunds and store credit for WooCommerce. Guest returns. No outside service, no monthly fee.

== Description ==

**Boxback adds a self-service returns portal to WooCommerce, and one queue where you approve and pay out every return.** Customers start a return from My Account or from a secure guest link. You see the RMA number and the exact refund for each line, and one click sends the refund or issues store credit. Free, with no account, no monthly fee and no outside service.

Almost a fifth of online sales come back as returns (NRF, 2025), and many stores still handle them by email and spreadsheet. Boxback gives your customers a form and gives you a queue.

= How it works =

1. **The customer asks.** From the Returns tab in My Account, or from a secure link if they checked out as a guest. They pick the items and quantities, choose a reason, add a photo, and choose a refund or store credit.
2. **You decide.** Every request lands in one queue in wp-admin with an RMA number and the exact amount for each line. Approve it (with a return label if you have one) or decline it with a note.
3. **You pay it out.** One click sends the refund through the payment gateway or issues store credit. Returned items go back in stock, and the customer follows every step on their own status page.

= What you get =

* **Refund amounts you can trust.** Amounts come from WooCommerce's own stored line totals and per-rate taxes, so partial refunds on discounted, multi-tax orders come out right. Plugins that start from the pre-discount price can over-refund orders that used a coupon.
* **Built to prevent double payouts.** Each payout is claimed in the database before any money moves and re-checked against the live order. A refund made outside Boxback blocks the payout until you have looked at it. If a payout is interrupted, a background check settles it or asks you.
* **Keep the sale.** Offer store credit next to refunds, so more returns turn into the next order instead of money out the door.
* **Your data stays in your store.** Boxback itself sends nothing to outside services: no tracking, no per-return fees. Your customers' details stay in your database.
* **Built the WooCommerce way.** Native WooCommerce emails, HPOS support, Action Scheduler, and WooCommerce's own refund API.

= Features for your customers =

* **A returns portal in My Account.** A Returns tab, plus a "Request return" button on every eligible order.
* **Guest returns.** Many shoppers check out as guests. A "Start a return" page (created for you) asks for the order number and email, then sends a return link to the address on the order, so only the buyer can use it.
* **A clear return request form.** Line items and quantities, a reason from your list, a note and a photo.
* **Refund or store credit.** You decide which options customers see.
* **A status page for every return.** A private link in every email shows where the return stands, your instructions, the label to download and the store credit code. Customers can cancel while a return is still pending or approved.

= Features for you =

* **One queue for every return.** Filter by status, search by RMA, email or order number, and see what you owe customers and what you paid out in the last 30 days.
* **RMA numbers.** Every request gets an `RMA-{order}-{sequence}` code that customers and staff can quote.
* **One-click refunds** to the original payment method, sent through the gateway exactly as WooCommerce's own refund button does. Shipping is refunded only when you check the box.
* **Store credit** as a one-use WooCommerce coupon, locked to the customer's email.
* **Automatic restocking.** Refunds restock the way WooCommerce does. Store credit restocks the returned lines once, with a note on the order.
* **Return labels.** Attach a PDF or image label (up to 4 MB) when you approve. It is kept in a protected folder, and only the customer with the link, or the order's owner, can download it.
* **Auto-approve, if you want it.** New requests can be approved the moment they arrive. EU withdrawals, subscriptions and bookings always wait for you, and paying out always stays your call.
* **Return windows and rules.** Set how many days a return is allowed, which order statuses qualify, and which product categories are excluded.
* **Cash on delivery, check and bank transfer.** When a gateway cannot refund through its API, the refund is still recorded against the order and the request becomes a "pay this customer" task, with the customer told how long it will take.
* **A timeline on every request.** Requested, approved, label added, package received, paid, canceled: who did what, and when. Key steps are also added as private notes on the order.
* **Nine native WooCommerce emails,** from "request received" to "your refund is on its way." They use your store's email styling and are edited under WooCommerce → Settings → Emails.
* **EU withdrawal button.** Supports the EU "Withdraw from contract here" requirement in force since June 19, 2026: no login, no reason, two steps, and an emailed confirmation. On by default for stores based in the EU; check your own legal requirements.
* **HPOS ready.** Works with both High-Performance Order Storage and the classic posts table.
* **Privacy tools.** Return requests appear in WordPress's personal data export, and erasing a customer anonymizes their requests while keeping the financial record.
* **Translation ready,** with a complete Hebrew translation and right-to-left layouts included.

= Boxback Pro =

Boxback is free and fully usable on its own. [Boxback Pro](https://tryboxback.com/pro) is an optional add-on for stores that want to keep more of every return:

* **Exchanges.** Customers swap an item for another size or color, or for anything in your shop, and see the price difference before they send. A cheaper replacement refunds the difference; a pricier one emails them a link to pay it.
* **Bonus store credit.** Offer extra credit, a percent or a fixed amount, when the customer picks store credit instead of a refund.
* **Smart auto-approve.** Approve returns on arrival only when they fit your rules: reason, amount, product, category and the customer's recent returns.
* **Return policies.** Return windows by category, final-sale products, and a restocking fee on refunds.
* **Revenue kept.** How much of what came back stayed in your store as credit or exchanges, which reasons cost you most, and your return rate per product.
* **CSV export** of the returns queue.
* **Priority email support.**

Pro is a one-time purchase with lifetime updates. No subscription. [See pricing](https://tryboxback.com/pricing).

Boxback shows nothing of Pro until you install it: no locked settings, no previews, no upgrade buttons. There is one short "About Boxback Pro" card under Settings and a link on the Plugins screen. Nothing that Boxback itself does is held back.

= What it does not do =

* It does not buy or print shipping labels. You upload a label you made with your carrier, or put return instructions and a return address in the approval email.
* Multi-currency switchers, WooCommerce Subscriptions and Product Bundles change what an order means. The Status tab flags them, and refund amounts on those orders should be checked by hand.

= Privacy =

**Boxback itself makes no external connections.** Nothing about your store, your orders or your customers is sent anywhere. Return requests live in your own database, and photos and labels in your own uploads folder.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to **WooCommerce → Returns → Settings** and set your return window, reasons and return address. Choose whether to offer store credit, and whether to approve new requests automatically. Activation creates a "Start a return" page for guest returns and the EU withdrawal form; link it from your menu if you like.
3. Check the **Status** tab: it flags anything in your environment that would get in the way, such as Plain permalinks or coupons switched off while store credit is on.

Requires WooCommerce 8.5 or newer, and pretty permalinks (any Permalinks setting other than "Plain"). Step-by-step guides are at [tryboxback.com/docs](https://tryboxback.com/docs).

== Frequently Asked Questions ==

= Is it really free? =

Yes. Every feature listed above the Boxback Pro section is in the free plugin, with no account, no license key and no time limit, and it never connects to an outside service.

= What is Boxback Pro? =

An optional add-on, sold separately at [tryboxback.com](https://tryboxback.com/pro) as a one-time purchase with lifetime updates. It adds exchanges, bonus store credit, smart auto-approve rules, category return windows, final-sale items, restocking fees, revenue reports and CSV export. The free plugin works the same whether or not you buy it, and it never connects to an outside service. Pro talks to Freemius, its license service, to activate and check your license and to deliver updates, and shares basic site details only if you opt in. It never sends order or customer data.

= How do customers request a return in WooCommerce? =

A **Returns** tab appears in My Account, and eligible orders get a "Request return" button on both the orders list and the order detail page. Customers choose the items and quantities they want to send back, pick a reason, choose a refund or store credit, and submit.

= Do customers need an account? =

No. Guests use the "Start a return" page: they enter their order number and email, and a return link goes to the address on the order, valid for 24 hours. Every email about a return then links to its status page, which needs no login. The EU withdrawal form on the same page needs no account either.

= How does store credit work? =

When you pay a return out as store credit, Boxback creates a WooCommerce coupon, usable once and only with the customer's email address, and emails the code. WooCommerce coupons must be enabled. Turn the option off under WooCommerce → Returns → Settings if you do not want to offer it.

= Why is the store credit smaller than the refund? =

Only in stores whose prices are entered before tax, which is most US stores. WooCommerce takes a coupon off before it adds tax, so a $48.00 coupon pays for $48.00 of goods and the tax on them. If the customer paid $48.00 plus $4.26 tax, a $48.00 credit buys the same items again, tax included; only shipping on the new order is extra. A $52.26 coupon would give them more than they paid. The customer's status page and email say so. In stores whose prices include tax, the credit is the full amount paid.

= Does it handle exchanges? =

Exchanges are part of Boxback Pro. An exchange filed while Pro was active stays visible to you and the customer if Pro is removed, with a note that it needs Boxback Pro to pay out.

= Are returned items put back in stock? =

Yes, for products that manage stock. Refunds restock the way WooCommerce's own refund button does. Store credit restocks the returned lines once, when the payout settles, and leaves a note on the order.

= Can I refund to the original payment method? =

Yes, whenever the gateway supports it. Paying a refund sends it through the gateway exactly as WooCommerce's own refund button does.

= What about cash on delivery, check or bank transfer orders? =

Those gateways cannot refund through an API, so the refund is recorded against the order for your bookkeeping and the request moves to "Awaiting payout". You transfer the money and click **Mark as paid**. The customer is told to expect it within the number of business days you set.

= Are the refund amounts right on orders with coupons? =

Yes, and this is the part most worth checking in any returns plugin. Amounts come from each line item's stored after-discount total and its per-rate tax figures, scaled by the quantity being returned. A plugin that reads the pre-discount subtotal instead can over-refund orders that used a coupon.

= What if a payout is interrupted halfway? =

The request stays in "Paying out". A background check (WooCommerce's Action Scheduler) looks at it after ten minutes: if the refund or coupon is on the order, the return is settled from it; if nothing is found, it moves to "Needs review" and you choose "It went through" or "It never happened, try again". Nothing is retried on its own.

= Can a customer return part of an order, then part of it again later? =

Yes. Each request only offers the quantities that have not already been requested, and refund amounts are always calculated against what is still refundable on the live order.

= When does the return window start? =

On the day the order was completed. Orders that are still processing count from the order date, so a store that never marks orders completed still gets a working window.

= Does this work with HPOS (High-Performance Order Storage)? =

Yes. The plugin declares HPOS compatibility and only ever reads orders through WooCommerce's own CRUD methods, so both storage modes behave identically.

= Where is the EU withdrawal button? =

In your site's footer, in the processing and completed order emails, and under the order on the order-received and view-order pages. It leads to a form on the "Start a return" page. Turn it on or off under WooCommerce → Returns → Settings. If you already link it from your own footer menu, remove the automatic footer link with `add_filter( 'returnos_withdrawal_footer_link', '__return_false' );`.

= Can I change the emails? =

Every email is a standard `WC_Email`, so subjects, headings and extra content are editable under **WooCommerce → Settings → Emails**. Templates can be overridden from your theme in `yourtheme/woocommerce/emails/`.

= Does the plugin send data anywhere? =

No. It makes no outbound connections of any kind.

= Who can see customer photos and return labels? =

Only you, from the return in wp-admin, and the customer, from their own return. Both are kept in `wp-content/uploads/returnos/`, which refuses direct requests on Apache and LiteSpeed (the plugin writes the `.htaccess` rule). On nginx, which ignores `.htaccess`, every file still has a random 32-character name that is never published; to block the folder there too, add `location ^~ /wp-content/uploads/returnos/ { deny all; }` to your server block.

= I used the hosted returns service with version 1.x. What happens when I update? =

The connection is removed automatically on update: the stored connection settings, the hourly check-in, the WooCommerce webhook and the WooCommerce API key the plugin created for it are deleted. Your return requests stay on your site, and the plugin now does on its own most of what the service did: store credit, auto-approve, labels and the timeline. Exchanges and CSV export are in Boxback Pro.

= I installed this plugin as Return OS. How do I move to Boxback? =

Boxback is the same plugin under a new name, by the same author. Install and activate Boxback: it switches the old Return OS plugin off for you (the two cannot run side by side) and keeps every return request, setting, email and page as it is. Your returns and settings are kept in Boxback. The old Return OS folder can stay where it is, or you can remove the folder `wp-content/plugins/return-os-for-woocommerce` with your host's file manager or FTP. Removing it that way runs no uninstall code, so no data is touched. While Boxback is active, the Plugins screen shows the old plugin as "Replaced by Boxback", with no Activate or Delete link.

= What happens to my data if I delete the plugin? =

Your return requests and settings are removed only if you check **Delete data on uninstall** in the settings first. Return requests are part of your store's financial history, so they are kept by default.

== Screenshots ==

1. Every return in one queue, with the money at a glance.
2. Customers return in three steps: items, reason, refund or credit.
3. Exact amounts per line, tax included, before you approve.
4. Customers track their own return. Fewer "where's my refund?" emails.
5. Pay with store credit, and the money stays in your store.
6. Guest returns and the EU withdrawal button, built in.
7. Exchanges that settle the price difference (Pro add-on, sold separately).
8. See how much you kept with the Revenue kept report (Pro add-on, sold separately).

== Changelog ==

= 2.4.0 =
* Renamed from Return OS to Boxback. Your return requests, settings, emails and pages are kept as they are, with nothing to migrate. If the old Return OS plugin is still active, Boxback switches it off on activation and says so once. The old folder can stay, or be removed with your host's file manager or FTP (no uninstall code runs, so no data is touched).
* Customer photos and return labels now live in a private uploads folder with a deny rule, and are shown only through links that check who is asking.
* The logged-out return, withdrawal and status forms carry a nonce.
* Notices appear only on the plugin's own screens, the Plugins screen and the Dashboard.
* Without Boxback Pro, the plugin no longer draws any of Pro's places: one "About Boxback Pro" card under Settings instead.
* Plain-text emails escape their links with esc_url().
* For developers: ReturnOS_Account::photo_url() is removed, because photos no longer have a public address.

= 2.3.0 =
* Settings: jump links to each section, a save bar that stays in view and warns about unsaved changes, and excluded categories picked as tick boxes with a filter for long lists.
* Boxback Pro's settings now sit in the same Settings tab and save with the same button. (Until 2.4.0, those places showed what Pro adds when Pro was not installed; 2.4.0 removed them.) Nothing in Boxback itself is locked: these are features of the separate paid add-on, Boxback Pro.
* New "Revenue kept" tab, filled in by Boxback Pro.
* Fixed: when a server cuts a very long settings form short (PHP max_input_vars), nothing is saved and the screen says why, instead of switching settings off.
* For add-ons: API 4, with returnos_pro_section_rules, returnos_pro_section_policies, returnos_pro_section_revenue and returnos_pro_unlock.

= 2.2.0 =
* New: a two-minute setup on first install. Six quick questions, one per screen: how long customers have to return, where parcels go (filled in from your store address), store credit and photos, reviewing or auto-approving requests, items that cannot be returned, and the EU withdrawal button. Every answer is an ordinary setting you can change later. Run it again from Settings.
* Fixed: on a fresh install, the first save of the Settings tab no longer replaces the return reasons with the single reason "Array".

= 2.1.2 =
* Fixed: a database error while taking the order lock is no longer treated as holding the lock; payouts wait or refuse instead.
* The "Pay the customer" card lists each part to pay by hand, with its order and payment method.
* New filters for add-ons: returnos_refundable, returnos_manual_payout_parts, returnos_never_happened_refusal, returnos_database_has_get_lock.

= 2.1.1 =
* A refund lowered below its quote, for example by a restocking fee in Boxback Pro, now comes off the goods. The shipping it includes is refunded in full, and the total paid is unchanged.
* A payout keeps the amount it was worked out from, so add-ons can report fees exactly.
* In block themes, menu links to the returns page keep their name while a shopper views a return's status.
* The auto-approve help names what always waits for you: EU withdrawals and orders with subscriptions or bookings.

= 2.1.0 =
* Exchanges and the CSV export are now part of Boxback Pro. Exchange requests already filed stay visible to you and the customer, with a note that they need Boxback Pro to pay out. Nothing is lost.
* The Returns screen has a "Pro" tab, and the plugins list has a "Go Pro" link. Nothing else changes, nothing is locked, and the plugin still makes no outside calls.
* New hooks for add-ons: bonus store credit, return windows per item, final-sale items, a default payout amount, notes on the request form, header buttons on the queue, and a panel on the request page. Each does nothing on its own.
* Store credit in stores whose prices exclude tax now says, on the status page, in the email and on the form, that it is applied before tax and so covers the tax too. The amounts are unchanged.
* The Status tab counts every open request, not only pending ones.
* The EU withdrawal link shows once per page, inside the theme's footer on block themes, and not again on pages that already show it.
* My Account's returns list fits narrow account columns and phones, and the "Cancel this return" button is styled like your theme's buttons.
* The progress steps on the status page mark the stage a return is at: an approved return no longer looks received.
* Variant names keep WooCommerce's "Linen Shirt - S" on every screen.
* A return's status page is headed "Your return" instead of "Start a return".
* Clearer wording on the approve form (shipping, the payment method) and in the return window help.
* Tested with WordPress 7.2.

= 2.0.0 =
* Everything now runs inside WordPress. The plugin no longer connects to an outside service.
* New: customers choose a refund, store credit or an exchange when they ask for a return.
* New: store credit is paid out as a one-use WooCommerce coupon, locked to the customer's email.
* New: exchanges for another variation of the same product, or any product in the shop. The replacement order is priced with the returned items as credit; a cheaper replacement refunds the difference on the original order, a pricier one emails the customer a payment link.
* New: returned items are restocked once when a store-credit or exchange return is paid out.
* New: a status page for every return, linked from every customer email, where customers see progress, download their label, find their credit code or pay for an exchange, and cancel while the return is pending or approved.
* New: return labels uploaded on approval, kept in a protected folder.
* New: auto-approve, never for exchanges, subscriptions or bookings.
* New: a timeline on every request, with key steps also noted on the order; "Mark received"; a figures row and CSV export on the queue.
* New: payouts are claimed in the database before money moves, re-checked against the live order, blocked while an outside refund on the order is unacknowledged, and reconciled in the background if interrupted, with a "Needs review" step instead of guessing.
* New emails: refund issued, manual payout pending, store credit issued, exchange payment due, exchange placed, return cancelled.
* The Hebrew translation now ships with the plugin and covers every string.
* Removed: the connection to the former hosted service, with its settings tab, hourly check-in, links to the hosted returns page and REST endpoints.
* Upgrading from 1.x removes the old connection automatically: its settings, the scheduled check-in, the WooCommerce webhook and the WooCommerce API key it created are deleted. A one-time notice confirms it.
* Tested with WooCommerce 11.3.

= 1.6.0 =
* Returns are accepted on processing orders as well as completed ones by default, because on many stores nothing ever marks an order completed. A store that already saved its settings keeps its choice.
* On WooCommerce 11.1 and later, this plugin's withdrawal button stays off by default once WooCommerce's own withdrawal form is switched on, so customers do not see two. The Status tab warns when both are on.
* In right-to-left languages the back arrow, the customer's name and email, and the email items table now lay out correctly.
* Changes to the former hosted service connection (final-sale categories, order statuses, subscriptions and bookings, order dates).
* Tested with WooCommerce 11.2.

= 1.5.0 =
* Guest returns: a "Start a return" page, created on activation and on update, where a customer without an account asks for a return link by order number and email. The link goes to the address on the order and works for 24 hours.
* The EU withdrawal button, required since 19 June 2026: a "Withdraw from contract here" link on every page, in order emails and on orders, a two-step form that needs no login, and an emailed confirmation with the statement and the time. On by default for stores based in the EU.
* Fixed: the Returns endpoint was registered on the site root, so a page at /returns/, usually the store's returns policy, showed the home page instead.
* Fixed: a customer email sent in the same request as an earlier one could go to the earlier customer's address.
* Order numbers pasted as "#1234" are now found.
* The personal-data exporter and eraser also find requests on the customer's own orders that were filed under a different billing email.
* WooCommerce Multilingual is reported as a multi-currency plugin only when its multi-currency mode is on.

= 1.4.1 =
* Fixed: My Account's Returns tab matched the customer's login email against the billing email on each request. It now lists the returns on the customer's own orders.
* Fixed: shop managers could open the Settings tab but not save it.
* Connection fixes for the former hosted service.

= 1.4.0 =
* Store credit and exchanges for stores connected to the former hosted service.

= 1.3.2 =
* Order lookup no longer uses a meta query WooCommerce reports as unsupported, which logged an "incorrect usage" notice on stores using the classic orders table.

= 1.3.1 =
* Fixed: on stores with sequential order numbers, looking up an order could return a different order that happened to sit at that internal ID.

= 1.3.0 =
* Changes to the former hosted service connection.

= 1.2.0 =
* Changes to the former hosted service connection.

= 1.1.0 =
* Added an optional connection to the former Boxback hosted service.

= 1.0.0 =
* First release: My Account return requests with item-level quantities, reasons and photos; wp-admin queue with approve, decline and refund; correct partial refunds on discounted and multi-tax orders; manual-payout flow for gateways without API refunds; four native WooCommerce emails; HPOS support; privacy exporter and eraser.

== Upgrade Notice ==

= 2.4.0 =
Return OS is now Boxback. Your returns and settings are kept; the old Return OS plugin is switched off for you. Photos and labels move behind authorised links.

= 2.3.0 =
A cleaner Settings tab with section links and a sticky save bar. Boxback Pro 1.1.0 shows its settings here.

= 2.2.0 =
A short guided setup for new stores, and a fix for the return reasons on a fresh install's first settings save.

= 2.1.2 =
Fixes a rare order-lock error during payouts, and lists each by-hand payout part. Needed by Boxback Pro 1.0.1 for exchanges.

= 2.1.1 =
A refund lowered by a fee keeps the shipping it includes whole, and menu links keep their name on the status page.

= 2.1.0 =
Exchanges and the CSV export move to Boxback Pro; exchange requests already filed stay readable. Also fixes the status page steps, the withdrawal link showing twice, and the returns list on narrow screens.

= 2.0.0 =
Store credit, exchanges, auto-approve, labels, a status page and CSV export, inside WooCommerce. (Exchanges and CSV export moved to Boxback Pro in 2.1.0.) If you used the hosted service with 1.x, the connection, its webhook and its API key are removed automatically; your return requests stay.

= 1.6.0 =
Stores using WooCommerce's own withdrawal form no longer show two buttons. Recommended for all stores.

= 1.5.0 =
Adds guest returns and the EU withdrawal button, required since 19 June 2026, and fixes a store's own /returns/ page being hidden. Recommended for all stores, and essential for stores selling in the EU.

= 1.4.1 =
Fixes returns missing from My Account when a customer's login and billing emails differ. Recommended for all stores.

= 1.0.0 =
First release.
