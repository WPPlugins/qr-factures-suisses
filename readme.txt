=== QR-factures suisses par Algoria ===
Contributors: algoriasarl
Tags: qr-facture, facturation, qr bill, invoice, switzerland
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.7.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Create a Swiss QR bill (QR-facture) as a PDF in WordPress with a French invoice editor, custom layouts and prices with or without VAT.

== Description ==

Create an invoice in Swiss francs by choosing a client and adding goods or services. Each line accepts a VAT rate and a price with or without VAT. WordPress generates a PDF with the amount due and its Swiss payment section.

* Save clients for reuse or find one by typing the first letters of their name.
* Create several invoice layouts. Position your logo, change the colours, and choose, reorder or add table columns.
* Preview an invoice while editing it. Reopen saved invoices, download the PDF and update their payment status.

The administration interface is in French. Access requires the WordPress manage_options capability. The plugin stores your client's details and invoice data on your own site and generates the PDF there.

The optional [QR-factures Plus add-on](https://app-demo.ch/qr-factures-plus/) creates a reusable layout from an existing invoice PDF. It is distributed separately. The free plugin does not require a subscription or contact the subscription service.

== Installation ==

1. Install and activate QR-factures suisses from the Plugins page in WordPress.
2. Open **QR-factures → Mon entreprise** and enter the business address and Swiss or Liechtenstein IBAN.
3. Open **Modèles de facture** to set up your invoice layout, then **Nouvelle facture** to create your first invoice.

The server needs PHP 8.2 or later with bcmath, DOM, GD, iconv and mbstring, and a WordPress database running MySQL or MariaDB with InnoDB.

== Frequently Asked Questions ==

= Do I need an external account to generate an invoice? =

No. The free plugin generates both the PDF and the Swiss QR Code on your WordPress hosting.

= Where are my invoices stored? =

The plugin stores the invoice records in the WordPress database. The PDF is rendered when an administrator previews or downloads it.

= Comment importer une facture PDF avec Plus ? =

Dans QR-factures → Modèles de facture, choisis « Créer un modèle avec ma facture ». Télécharge le module Plus, téléverse le ZIP dans WordPress et active-le. Reviens dans le même menu et choisis « M’abonner à Plus ». L’import nécessite WordPress 6.5 ou ultérieur, HTTPS et un abonnement mensuel de 19 CHF par site. L’analyse du PDF se fait dans le navigateur.

Plus uses the site URL and an installation identifier to manage access through Algoria’s licensing service. Stripe handles billing. See [subscription terms and data use](https://app-demo.ch/qr-factures-plus/#abonnement).

== Source code and licenses ==

The invoice editor scripts in assets/ are included as source code. The preview uses Mozilla PDF.js 6.3.289. Its browser module and worker are bundled locally from the [pdfjs-dist distribution](https://www.npmjs.com/package/pdfjs-dist/v/6.3.289). The [corresponding source code and build instructions](https://github.com/mozilla/pdf.js/tree/v6.3.289) are available under Apache 2.0. PDF.js includes its license in assets/pdfjs. Invoice previews use the standard fonts on the device.

The PHP packages and their exact source revisions are listed in composer.lock. Run composer install --no-dev in the plugin directory to install them. Upstream notices accompany the packages in vendor/. These include Sprain Swiss QR Bill, FPDF, Endroid QR Code, BaconQrCode and Symfony. The kmukku/php-iso11649 library is by Keijo Mukku and uses the MIT license. The notice for the ICU data distributed with Symfony Intl is included in licenses/ICU.txt.

== Changelog ==

= 1.7.2 =
* Added a step-by-step guide to obtaining and activating the separate PDF import add-on.

= 1.7.1 =
* Removed bundled fallback fonts from the invoice viewer.
* Sanitized invoice, template and client form fields before storage and extension hooks.

= 1.7.0 =
* Initial directory release with Swiss QR-bill generation, a client address book, custom invoice templates, PDF previews and invoice status tracking.
