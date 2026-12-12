=== Orboni for WooCommerce ===
Contributors: orboni
Tags: crypto, cryptocurrency, usdt, bitcoin, payment gateway
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept USDT, USDC, BTC, ETH and other coins straight to your own wallets. Non-custodial: Orboni never holds your money.

== Description ==

Orboni adds "Crypto" to your WooCommerce checkout. The buyer places the order, picks a coin on Orboni's payment page and pays from any wallet or exchange. The money goes straight to the wallet addresses you set in your Orboni dashboard; Orboni never receives, holds or forwards it. When the payment is final on the chain, the order is marked paid by itself.

**What buyers can pay with**

* **USDT** on TRON, Ethereum, BNB Chain, Solana, TON, Polygon, Arbitrum, Optimism and Avalanche
* **USDC** on Ethereum, Base, Solana, Polygon, Arbitrum, Optimism, Avalanche, BNB Chain and Stellar
* **DAI** and **PYUSD**
* **BTC**, **ETH**, **BNB**, **SOL**, **TRX**, **POL**, **AVAX**, **LTC**, **DOGE**, **BCH**, **XRP**, **XLM** and TON's **GRAM**

The payment page offers only the coins you have set a wallet for in the Orboni dashboard.

**How it works**

* The buyer picks "Crypto" at checkout and is sent to Orboni's payment page, in their language, with the order's items and total in your store's currency.
* The page shows the exact amount in the chosen coin, an address and a QR code, and follows the transfer on the chain.
* Orboni tells your store with a signed webhook, and the order moves on: on hold while the payment confirms, then processing (or completed) once it is final.
* Without a webhook the plugin still reads the payment back when the buyer returns to your store, and checks again by itself ten minutes after the page opens and after it expires, until a day later, since Orboni still accepts a payment that arrives late. A payment still on its way or held for your review is checked, further apart, for up to 14 days. A paid order is checked for two more days, in case its payment leaves the chain.

**Built for real orders**

* Works with the block checkout and the classic checkout, and with WooCommerce's order tables (HPOS).
* Underpaid and reversed payments, and payments held for your review, put the order on hold with a note, so nothing is completed or shipped by mistake. If money on its way, held, part paid, or paid short of a total that grew since, then leaves the chain or is never confirmed, the order is pending payment again, or cancelled once its payment page has run out, and you get an email; on a page of an order that was paid another way, or no longer waits for a payment, the order is left as it is, with a note and an email. An overpaid order is marked paid, and its note says how much arrived.
* An order paid with crypto and then set back to pending payment, on hold, failed or cancelled gets a note and an email. A change made on its screen says whether that screen was opened before the payment, which saves the status it showed (then it asks you to set the order back); any other change asks you to check it. WooCommerce's time limit for unpaid orders never cancels such an order.
* Once an order is paid, through Orboni, another payment method or by hand, its other payment pages are closed while nobody has begun paying them, so it cannot be paid twice. A page where the buyer has chosen a coin, or with money on its way, stays open: if it is paid as well, a note and an email ask you to send that payment back (an order you moved on by hand takes it as its payment instead, with a note). Money held for your review or part paid on another page of a paid order, and more money after it was paid that Orboni's webhook reports, get a note and an email too. Part of a payment on a page that would still pay the order (one you moved on by hand, or one whose money left the chain) is said as such: the page asks the buyer for the rest, and nothing is to be sent back yet.
* A buyer who comes back and pays again gets the same payment page while it has more than five minutes left, or whatever time it has left once they have chosen a coin on it, and a fresh one after that. If a payment has already arrived or is on its way, they see their order instead, or the page that asks for the rest of a part payment.
* The payment page's back link closes that page while nothing is paid and no coin is chosen on it, so a buyer who goes back to pay another way cannot pay it as well. A page where the buyer has chosen a coin is left open, since they may have sent the payment from an exchange, and a note says so. Orboni's payment page chooses the coin by itself when it offers a single coin on a single network, so then the back link leaves the page open. When a payment page runs out unpaid while the buyer has chosen a coin on it, or on another of the order's pages, the order is not cancelled until an hour after that page's end, with a note. When the buyer cancels the order, or WooCommerce's time limit or another plugin's scheduled work does, a page where they chose a coin is left open, with a note, while it is open and for an hour after it ran out, and is closed then unless money is on its way on it: a payment that completes on it before then still pays the cancelled order. An order you cancel, put in the trash or delete has its payment pages closed at Orboni while they could still be paid, so money sent to one later is held for your review instead of paying the order. A page with a payment already on its way is left open, and a note asks you to check it in the Orboni dashboard.
* Test keys let you try the whole flow before you take real payments.

Your store can sell in US dollars, euros, pounds, Swiss francs, złoty, Czech koruna, forints, lei, Danish, Swedish and Norwegian kroner, Icelandic krónur, lira, yen, won, yuan, Hong Kong and Singapore dollars, rupees, rupiah, ringgit, pesos (Philippine and Mexican), baht, shekels, Australian, New Zealand and Canadian dollars, reais, rand, hryvnias, Argentine and Chilean pesos, dirhams, riyals, Taiwan dollars and đồng. Orboni turns the price into dollars at the rate of the day (the European Central Bank's, or the market's for a currency the ECB does not publish), and the buyer pays that in the coin they pick. A payment is worth at least $1.

== Installation ==

1. Install and activate the plugin (WooCommerce must be active).
2. Sign up at [orboni.com](https://orboni.com), add a project and set the wallet addresses you want to be paid to.
3. In the Orboni dashboard, under Developers → API keys, copy the secret key. Use a test key (`sk_test_…`) first.
4. In WordPress, go to WooCommerce → Settings → Payments → Orboni, paste the secret key and enable it.
5. In the Orboni dashboard, under Developers → Webhooks, add an endpoint with the address shown on the plugin's settings page (`https://your-store.example/wp-json/orboni/v1/webhook`) and paste its signing secret (`whsec_…`) into the plugin's settings.
6. Place a test order. Once it works, switch to your live key.

== Frequently Asked Questions ==

= Does Orboni hold my money? =

No. Buyers pay to the wallet addresses you set in your dashboard, and the money is yours from the moment it is on the chain. Orboni watches the chain and tells your store; it never has your keys or your coins.

= My store is not in US dollars. =

Orboni takes 37 currencies, listed above: the payment page shows the order's total in your store's currency, and the buyer pays its worth at the rate of the day. In a store with a currency outside the list crypto is not offered at checkout, and the settings page says so.

= What happens if a buyer sends too little or too much? =

Too little: the payment page asks for the rest, and the order stays on hold with a note. If the page expires part paid, the order stays on hold for you to settle with the buyer. Too much: the order is paid, and a note says how much arrived in all; send the difference back from your own wallet. Only a payment far above the total (over twice it, and over $50 more) to a Bitcoin-style address is held for your review in the Orboni dashboard first, since it may be someone else's payment; the order stays on hold until you accept it there.

= How do refunds work? =

The money is in your wallet, so you send a refund from there. Record it in the Orboni dashboard to keep your records and the buyer's receipt right.

= Where are the logs? =

Turn on "Debug log" in the plugin's settings, then look under WooCommerce → Status → Logs for the source "orboni". Errors are logged even with it off. Keys and signing secrets are never logged.

= Can I use one Orboni project for several stores? =

Yes. Each store adds its own webhook endpoint, and each one acts only on its own orders.

== External services ==

This plugin connects to Orboni (https://orboni.com), the payment service it exists for. Without it the plugin does nothing.

* **When a buyer places an order with "Crypto"**, the plugin sends Orboni the amount in US cents, the order's items and number, your store's name, the buyer's email address, the buyer's language, the addresses to return the buyer to, the order's id and a short hash of your site's address (to tell your stores apart). Orboni uses them to draw the payment page and to send the buyer a receipt.
* **When the buyer returns or places the order again, when a webhook arrives, and in scheduled checks**, the plugin asks Orboni for the payment's status by its session id. The checks run after the payment page is opened and after it expires, until a day after it expires; while a payment is on its way or held for your review, for up to 14 days; for two days after the order is paid or taken back; and again later when one could not be finished, until three days after the page expires.
* **When the buyer leaves the payment page by its back link**, the plugin asks Orboni to close that page by its session id while nothing is paid and no coin is chosen on it, so it can no longer be paid. **When an order is paid**, the plugin reads the order's other payment pages (not one it last saw paid or run out) and asks Orboni to close each that is open with nothing paid and no coin chosen: after the request that paid it, or, when Orboni's webhook paid it, in a background action of its own. **When an order is cancelled, put in the trash or deleted**, the plugin reads its payment pages (not one it last saw paid, or run out more than a day ago) and asks Orboni to close each that could still be paid and has no payment on its way; a page where the buyer chose a coin, when the cancel was not yours, an hour after that page ran out instead, after reading it again.
* **Orboni sends your store webhooks** about the payment to `/wp-json/orboni/v1/webhook`, signed with your endpoint's secret.
* The buyer pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. "Crypto" at checkout.
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The plugin's settings in WooCommerce → Settings → Payments.
4. An order paid with crypto, with Orboni's notes.

== Changelog ==

= 1.0.4 =
* Your store recognises its own payment pages by the home address saved in WordPress, not the one a language plugin (WPML's or Polylang's language folders) or an https request shows: a page made in one language could be taken for another store's when its webhook arrived. Pages made by earlier versions are still recognised.
* When your site cannot send an email, the plugin's log says the email to you could not be sent, instead of saying it was sent. The note on the order says it all the same.
* When Orboni's webhook pays an order, the close of its other payment pages runs a minute later, once the webhook is done with the order, instead of finding the order busy and waiting for the next check.
* When an order's payment page runs out unpaid while the buyer has chosen a coin on it, or on another of the order's pages, the order is no longer cancelled at once: the buyer may have sent the payment from an exchange. It waits until an hour after that page's end, with a note, and is cancelled then if nothing arrived. WooCommerce's time limit for unpaid orders waits for it too.
* A buyer is never sent back to a payment page that asks less than the order comes to now (an order edited after the page was made): the order's own pay page asks for what is due instead, and the order's page no longer tells them the order will be confirmed by a payment that does not cover it, or by one on a refunded order.

= 1.0.3 =
* The payment page's back link no longer closes a page where the buyer has chosen a coin, since they may have sent the payment from an exchange (it stays open, with a note, once), nor one past its time. Placing the order again goes back to a page with a coin chosen instead of opening a second one beside it. When the buyer cancels the order (or WooCommerce's time limit, or another plugin's scheduled work), such a page stays open, with a note, until an hour after it ran out, and is closed then unless money is on its way on it; a payment that completes on it before then still pays the order.
* A payment page of another site or another order (in a copy of your site's database, say) is never closed from your store.
* Once an order is paid (through Orboni, another payment method or by hand), its other payment pages are closed while nobody has begun paying them, so the order cannot be paid twice. A page where the buyer has chosen a coin, or with money on its way, stays open. When Orboni's webhook paid the order, the pages are closed in a background action, so the webhook's answer never waits for them.
* A second payment on an order already paid ("paid as well"), more money after it was paid (as Orboni's webhook reports it), money held for your review or part paid on another of its payment pages, and money that leaves the chain or is never confirmed, on any of its pages, now email you too, besides the note on the order. A payment in full on the payment page of an order refunded or in the trash emails you too. Money on the payment page of an order paid another way, refunded or in the trash is no longer described as putting it on hold; part of a payment on a page that would still pay the order is said as such, with nothing to send back yet.
* An order paid with crypto and set back to another status gets a note and an email, saying whether its screen was opened before the payment (and asking you to set it back), or asking you to check another change. WooCommerce's time limit for unpaid orders no longer cancels such an order.
* Long product names are shortened for the payment page without PHP's mbstring extension, which WordPress does not require.

= 1.0.2 =
* The buyer's way back from the payment page names that page, and it is read first. While it can still be paid, the buyer is sent back to it, never to a newer one.
* The payment page's back link closes that page, and no other, so a buyer who goes back to pay another way cannot pay it as well. The order still waits to be paid.
* A buyer who leaves a part-paid payment page by its back link is sent back to it for the rest while it is open, or to the order's page, instead of the checkout and a new order.
* When the order's payment page cannot be read, placing the order again asks the buyer to try again in a minute, instead of opening a second page beside one that may have money on it. Only a page Orboni does not have is replaced.
* Scheduled checks go on until a day after the payment page expires, since Orboni still accepts a payment that arrives late. Before, they stopped an hour after it. A payment on its way or held for your review is checked, further apart, for up to 14 days.
* A check that fails while a payment is on its way, part paid or held for your review is tried again for as long as that payment is checked, not only for three days. A page Orboni does not know (after switching between test and live keys, say) is no longer read again every few minutes, and its webhook is answered as handled.
* An order cancelled, put in the trash or deleted (by you, WooCommerce's time limit, the buyer or another plugin; the orders list's trash and permanent delete included, with orders in their own tables or as posts) has its payment pages closed at Orboni while they could still be paid: open, or expired less than a day ago and not held for review. Money sent to one then is held for your review in the Orboni dashboard. A note says so, or asks you to close the page there when that could not be done. A page with money on its way, part paid while open, or paid and not recorded yet is never closed, since that would hold the payment for review: a note asks you to check it in the Orboni dashboard. A page that cannot be read is not closed either: a note names it. A page last seen paid, or run out more than a day ago, is not asked about, so putting many old orders in the trash sends nothing to Orboni. When Orboni does not answer, cancelling waits five seconds at most, not for each page. An order cancelled because its page ran out with nothing paid keeps that page, so a late payment still completes it.

= 1.0.1 =
* When the order could not be updated, its payment is tried again for about three days: by the webhook, the buyer's return or a scheduled check. Before, the order could stay unpaid for good.
* WooCommerce's emails, stock changes and other actions for a new status run only once that status is saved. Before, they could run for an order that was still unpaid.
* When another plugin stops those actions half-way, WooCommerce's own (the stock, the downloads and the order emails) are finished and a note says what to check. Other plugins' actions that had begun are not run twice.
* Scheduled checks find a payment that left the chain, for two days after the order is paid, also when the webhook was lost. They also find a payment made on an earlier payment page.
* A paid order is not put back on hold by a request that had read it before it was paid.
* When a payment on its way is no longer on the chain, the order is pending payment again, or cancelled once the page has expired. Before, it stayed on hold.
* An order whose money came back goes back to the status it had, such as Completed.
* A payment made on another page after the first one left the chain pays the order.
* Placing the order again when a payment has arrived or is on its way shows that order, or the page that asks for the rest, instead of a new payment page.
* A payment is recorded when the buyer had gone back and chosen another payment method. If the order was paid that way as well, a note says so.
* When an order was moved on by hand before its payment was recorded, the payment is added to it, with a note. An order that was refunded by hand is left as it is, with a note.
* An order in another plugin's status, such as one for packed orders, is put on hold when its payment leaves the chain. Before, it was missed.
* An amount Orboni does not take is named at checkout, instead of "not available right now". WooCommerce 8.0's block checkout shows its own general message in place of the plugin's.
* Uninstalling removes the plugin's scheduled checks.

= 1.0.0 =
* First release: the block and classic checkout, prices in 37 currencies, signed webhooks, read-backs without a webhook, HPOS.
