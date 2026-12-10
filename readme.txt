=== Infopan Rechnung – Invoices for WooCommerce ===
Contributors: ozkaya32
Tags: invoice, pdf invoice, woocommerce, rechnung, german invoice
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create PDF invoices for WooCommerce orders automatically – with sequential numbers, VAT and the invoice attached to the order email.

== Description ==

Infopan Rechnung creates an invoice for your WooCommerce orders – without manual work and without fees per invoice.

= Features =

* PDF invoice for every WooCommerce order – automatically when the payment arrives or the order status changes, or with one click in the order list
* Sequential invoice numbers with your own prefix and format; you can continue an existing number range
* Delivery notes (Lieferschein) without prices, with their own number range and the delivery address
* VAT shown per tax rate, discounts and shipping shown separately
* Notes for small businesses (§ 19 UStG), reverse charge for EU business customers and tax-free exports
* Optional VAT ID field at checkout (classic and block checkout)
* Invoice attached to the WooCommerce order email, or sent in its own email
* A clean basic template in German with your logo, company details, bank details and payment terms
* Invoice list with PDF download in the WordPress admin
* Issued invoices are never changed: the PDF is archived with its checksum in a protected folder on your server

There is no limit on the number of orders or invoices. All features in this plugin work without time limits, quotas or registration. Your invoices and settings are stored in your own WordPress database.

= Infopan Rechnung Pro (separate plugin) =

If your shop needs more, Infopan Rechnung Pro is available as a separate, paid plugin. It adds credit notes and cancellation invoices, e-invoices in XRechnung and ZUGFeRD format, DATEV and CSV export, bulk download (ZIP) and bulk actions, payment reminders, quotes, prepayment invoices, invoices in more languages, invoices in the customer account, invoice search, an activity log and multiple templates. When you switch, your existing invoices, numbers and settings stay as they are.

[Learn more about Infopan Rechnung Pro](https://infopan.de/programme/rechnung/?utm_source=wporg&utm_medium=readme&utm_campaign=infopan-rechnung&utm_content=description)

= Privacy and external services =

This plugin does not connect to any external service. It does not send any data outside your website. PDF files are created on your own server. The links to the Pro product page only open when you click them.

= Note =

This plugin helps you create invoices. It is not legal or tax advice. Please check with your tax advisor which invoice requirements apply to your business.

== Installation ==

1. Install and activate WooCommerce.
2. In WordPress go to Plugins → Add New, search for "Infopan Rechnung", install and activate it.
3. Open WooCommerce → Invoices → Settings and enter your company details, logo and the first invoice number.
4. Place a test order: the invoice is created when the payment arrives or the order status changes to "Processing" or "Completed" (you can choose this in the settings).

== Frequently Asked Questions ==

= Is this a trial version? =

No. This is a complete free plugin. Its features have no time limit, no quota and no registration. Pro is a separate plugin with additional features.

= Do I have to pay per invoice? =

No. There are no fees per invoice.

= Where are my invoices stored? =

In your own WordPress installation: the invoice data in your database, the PDF files in a protected folder inside wp-content/uploads. Shop managers download them in the admin.

= Can I continue my existing invoice numbers? =

Yes. Enter the next number in the settings. Numbers that were already used are skipped, and the counter never goes back.

= Does the plugin create e-invoices (XRechnung / ZUGFeRD)? =

No. E-invoices in XRechnung and ZUGFeRD format are part of Infopan Rechnung Pro, a separate plugin.

= Can I create credit notes or cancellation invoices? =

These are part of Infopan Rechnung Pro, a separate plugin.

= What happens to my data if I switch to Pro? =

Pro uses the same data. Your invoices, invoice numbers and settings stay as they are, and the next number continues without a gap. This plugin is deactivated automatically so that no invoice is created twice.

= What happens if I uninstall the plugin? =

By default your invoices and settings are kept. They are only deleted if you choose this option in the settings before uninstalling.

= Is the plugin available in German? =

The invoices are always printed in German. The admin screens are translated through translate.wordpress.org.

== Screenshots ==

1. Invoice list with PDF download.
2. Settings: company details, logo, tax and invoice numbers.
3. An invoice PDF created from a WooCommerce order.
4. The invoice column in the WooCommerce order list.
5. The invoice box on the order screen.

== Changelog ==

= 1.0.3 =
* Settings page: a small link to our other plugins on WordPress.org, which can be hidden.

= 1.0.2 =
* New: delivery notes (Lieferschein) – created in the order screen, without prices, with their own number range (prefix LS-) and the delivery address.

= 1.0.1 =
* First release on WordPress.org.
