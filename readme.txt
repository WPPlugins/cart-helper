=== Cart Helper – Abandoned Cart Recovery for WooCommerce ===
Contributors: makeonce
Tags: woocommerce, abandoned cart, cart recovery, checkout, email
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Email a reminder about an abandoned cart or an unpaid WooCommerce order, with a link to finish the purchase.

== Description ==

Cart Helper helps a WooCommerce store remind customers about purchases they did not finish. It runs on your own WordPress site and sends messages through your site's email setup.

How the cart reminder works:

1. With the consent field on (the default, keep it on in the EU), the customer enters an email address at checkout and ticks the consent box, which is not ticked by default.
2. If there is no activity for the time you set (150 minutes by default), the checkout counts as abandoned.
3. The customer receives one message with a link that restores the cart. The link does not log anyone in.
4. If the customer buys, no reminder is sent.

Features:

* One reminder about an abandoned cart.
* One optional payment reminder for an unpaid order (45 minutes by default), with a payment link valid for up to 2 days. It has its own switch.
* Classic checkout and block checkout. Works with High-Performance Order Storage (HPOS) enabled or disabled.
* Optional exit popup on desktop computers, in the cart and checkout, that asks for an email address to save the cart.
* Message editor with preview and a test message sent to your own test address.
* Dashboard, list of saved carts and reports. Click recording is off by default. When you turn it on, a paid order counts as recovered when it was paid after a message and the customer clicked its link within the attribution window (7 days by default). Clicks that may come from email security scanners are marked as uncertain.
* Opt-out link in customer reminders.
* Safeguards: hourly limits for sent messages and for new saved carts, at most 2 cart messages per address in 7 days, basic bot protection, and a sending pause when the site looks like a staging copy or its address changes.
* Status screen with an error log and a diagnostic report that you can copy. The report is not sent anywhere.
* Interface in English, with a Polish translation included.

Everything is off after a fresh install. The plugin does not collect addresses or send messages to customers until you turn sending on.

Results depend on your store, your customers and email delivery. The plugin cannot guarantee that a message reaches the inbox or that a customer will buy.

= Privacy =

Data is stored in your site's database.

* **Saved carts:** email address, cart contents and value, timestamps, message history, link clicks (only if you turn click recording on), and the date, version and wording of the consent. If a customer has the block checkout open in two tabs in different languages, the recorded consent version and wording are those of the page loaded last.
* **Retention:** by default the email address and cart are deleted 7 days after the last activity. The rest of the record (including an order number, if there is one) is kept for statistics and deleted after 90 days. Both periods can be changed. A record may be removed earlier, for example after a purchase that needs no further tracking.
* **Withdrawing consent:** unticking the box at checkout, or using the opt-out link in a cart message, deletes the saved address and cart. The opt-out link stops the cart reminders for every cart saved with that email address. A checkout page that was already open does not save the address again unless the box is unticked and ticked once more (for this, a one-way fingerprint of the address is kept for 7 days). After a purchase, the consent box on the block checkout starts unticked again.
* **Repeat protection:** after a cart message is sent, a one-way fingerprint of the address is kept for 7 days.
* **Opt-out from payment reminders:** a marker is saved in the order and applies to other orders with the same email address. A one-way fingerprint of the address is also kept with no time limit, so the choice still works after the order data is removed.
* **Link clicks:** off by default. If you turn on "Record link clicks" in Settings, the plugin records when a link from a message is opened and whether a paid order followed. Turning it off stops new records; earlier ones are kept as long as the statistics history. Its messages have no tracking pixel added by Cart Helper.
* **How long the opt-out link works:** until the saved data of that cart or order reminder is deleted (by default 7 days after the last activity). After that there is nothing left to send for that record.
* **Exit popup:** to show the popup only once, it stores a single flag in the browser (`sessionStorage`, key `cartHelperPopupSeen`). It holds no personal data and is removed when the browser tab is closed. Check what your cookie notice has to say about it.
* **WordPress privacy tools:** the data saved by the plugin can be exported and erased, including payment reminder records linked to orders placed with that email address. Erasing does not delete the orders. The opt-out marker in an order and the one-way fingerprint of an opted-out address are kept so that the opt-out keeps working. When WooCommerce removes personal data from an order, the plugin deletes its records linked to that order. The export also lists orders with a payment reminder opt-out. The plugin also adds a suggested text to the privacy policy guide.
* **Uninstalling:** data is kept unless you tick the option to delete all plugin data on uninstall.
* **Diagnostics:** errors are written to the WooCommerce log. The plugin filters out email addresses, link tokens, order keys, phone numbers and IP addresses using patterns. Patterns cannot recognise names or postal addresses in messages from other software. Read a report before you share it.

**Setting without a consent field (only where the law allows it).** This option is intended only for countries whose privacy and data collection laws allow it. Being outside the EU is not enough. If your store is in the EU or sells to customers in the EU, keep the consent field on. The store owner can turn the consent field off, after a confirmation. The plugin then saves the email address and cart entered at checkout or in the exit popup without a ticked box. You can add a short notice with a "No, thanks" link below the email field; it is empty by default, and while it is empty customers see nothing below the email field. "No, thanks" applies to the current cart and visit. It does not block the address, because anyone can type someone else's address into a form. When a customer opts out with the link in a message after this setting has been used, a one-way fingerprint of the address is kept with no time limit, so that the choice is respected. A ticked consent box in a later purchase still works. If you turn the consent field back on, reminders still waiting for customers saved without it are cancelled and their saved email address and cart are deleted. With many records, this continues in the background.

**Payment reminders do not use the consent box.** If you turn them on, they go to the address in the unpaid order. They list the products, quantities, prices and variation attributes, not other item data such as personalisation text.

As the store owner, you are responsible for the legal basis for saving data and sending messages, and for your privacy policy. The plugin does not provide legal advice.

= External services =

This plugin does not connect to external services. It sends no telemetry or usage data to the author or to anyone else, and its fonts and scripts are included in the package. Clicks on links in its messages are not recorded unless you turn that on, and then only in your own database (see Privacy). Email is sent with the WordPress `wp_mail()` function. If your site uses an SMTP plugin or an email provider, that service handles the messages according to your configuration.

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate Cart Helper.
3. Open **Cart Helper** in the WordPress admin menu.
4. In **Settings**, review the consent text, the privacy information and the data retention periods.
5. In **Messages**, edit the texts, save your test address and send a test message.
6. In **Settings**, turn **Sending enabled** on. In **Messages**, choose which reminders are active.
7. Check the **Status** tab.

Scheduled messages use Action Scheduler, which comes with WooCommerce. It relies on WP-Cron. On a store with little traffic, set up a server cron job so that tasks run on time.

== Frequently Asked Questions ==

= Does it work with the block checkout? =

Yes, it supports both the block checkout and the classic checkout. Checkouts built with custom code may not work.

The consent box on the block checkout needs WooCommerce 8.9 or newer, which is also the minimum version for this plugin.

= Are products with custom options restored? =

The cart link restores the product, the variation and the quantity. Extra data added by other plugins, such as personalisation text, bundles or paid options, is not saved. Such a product may come back without it, or may not be added at all. Test your own products before you turn sending on.

= I use a page cache or a CDN. Is there anything to set up? =

Pages opened from links in messages send headers that ask not to cache them. Some caching tools can be set to ignore such headers, so make sure that addresses with the `cart-helper-restore`, `cart-helper-pay` and `cart-helper-optout` parameters are not cached. The links contain a secret token, and your server or CDN may write it to its access logs, so limit who can read them.

= Does it work with HPOS? =

Yes. Orders are accessed through the WooCommerce order functions.

= Does it make my store compliant with the GDPR? =

No plugin can do that on its own. Cart Helper provides a consent field, opt-out links, data retention and WordPress privacy tools. The legal basis, the consent wording and the privacy policy are your responsibility. Ask a lawyer if you are not sure.

= Why are messages not arriving? =

Check the **Status** tab first. Then check that sending is enabled, that WordPress can send email (an SMTP plugin may help), that scheduled tasks are running, and the spam folder. A successful `wp_mail()` call means that the message was passed on for sending, not that it was delivered.

= I copied my store to a staging site. Will it email my customers? =

The plugin pauses sending when it detects a changed site address or a non-production environment type. Detection cannot cover every kind of copy, for example one that keeps the same address and is marked as production. Check the copy before using it.

= I changed my domain and sending stopped =

Open the Cart Helper dashboard and use the button in the notice to confirm that this is the same store and resume sending.

== Screenshots ==

1. Dashboard with recovered sales, sent messages, link clicks, daily charts and recent carts (example data).
2. Message editor for the cart reminder, with a live phone preview and a test message (example data).
3. The cart reminder email with the product list, a button that restores the cart and an opt-out link (example data).
4. List of saved carts and unpaid orders with filters and statuses; email addresses are masked (example data).
5. Settings: the main sending switch, the payment reminder, hourly limits, the exit popup and timing (example data).
6. Reports on abandoned checkouts for the last 7, 30 and 90 days (example data).
7. Messages: when each reminder goes out, its on/off switch and its results (example data).

== Changelog ==

= 1.1.0 =
* Cart Helper sends one message for an abandoned cart and, if you turn it on, one payment reminder for an unpaid order. Each is sent once per cart or order.
* Scheduled tasks from earlier versions are taken over safely; nothing is sent twice and links from earlier messages keep working.
* The plugin author is now MakeOnce.

= 1.0.10 =
* Internal changes to how messages are scheduled.

= 1.0.9 =
* The e-mail template output is sanitized after placeholders are filled; translations load on init.

= 1.0.8 =
* After a payment reminder is sent again by hand, the unsubscribe link from the earlier message keeps working.

= 1.0.7 =
* A payment reminder sent by hand now respects an opt-out or a payment made while it was being prepared.
* A reminder is postponed when quiet hours set by another plugin begin while it is being prepared.

= 1.0.6 =
* An opt-out from payment reminders is confirmed only after a message already being handed over has left.
* New hooks for developers; they are asked again just before sending.

= 1.0.5 =
* Developers can provide their own layout of the message with a filter.

= 1.0.4 =
* The record history describes why a message was skipped by an external rule.
* The test message notice for payment reminders now says where the link leads.

= 1.0.3 =
* Internal change; no change in behaviour.

= 1.0.2 =
* The message editor now has the same header as the other plugin screens.

= 1.0.1 =
* The message editor now shows the plugin menu.

= 1.0.0 =
* Initial release.
