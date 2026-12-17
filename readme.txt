=== Krepling Pay for WooCommerce ===
Contributors: krepling
Tags: payments, checkout, woocommerce, subscriptions, wallet
Requires at least: 6.5
Tested up to: 7.0
Requires PHP: 8.0
Stable tag: 1.3.13
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Requires WooCommerce: 8.2

Embedded WooCommerce checkout with Krepling login, saved payment methods, and account management.

== Description ==

Krepling Pay is not a traditional WooCommerce payment gateway.

Instead of only processing payments, it provides a complete checkout and account experience embedded within WooCommerce.

Features include:

* Embedded customer login within checkout
* Support for saved payment methods (wallet functionality)
* Subscription-ready checkout flows
* Secure handling of payment data through external services
* Seamless integration with WooCommerce checkout

Krepling Pay is designed for platforms that require more than just payment collection, enabling full customer lifecycle interactions during checkout.

== External Services ==

This plugin relies on external services to provide checkout, login, wallet, address lookup, and payment-related functionality.

= Krepling Pay APIs (https://services.krepling.com, https://krepling-gateway.krepling.com, https://pci.krepling.com and https://hosted-fields.krepling.com) =

What the service is used for:
* Embedded checkout and account functionality
* Customer login, one-time password (OTP) verification, and saved payment methods
* Retrieving checkout configuration and payment-related data
* Address autocomplete token generation and maps configuration

What data is sent and when:
* When the merchant configures or uses the plugin, the plugin may send merchant credentials and site information such as Merchant ID, Secret Key, site URL, and plugin version to Krepling services in order to authenticate requests and return configuration needed by the plugin
* When a customer uses checkout, login, wallet, or account-management features, the plugin may send customer-entered data needed to complete that action, such as name, email address, phone number, OTP code, shipping address, billing address, cart and order details, and payment-related data
* This data is sent only when the related feature is used

Terms of Service:
* https://pay.krepling.com/terms-of-service/

Privacy Policy:
* https://pay.krepling.com/privacy-policy/

= Krepling Checkout Studio (https://services.krepling.com) =

What the service is used for:
* Reading the checkout design the merchant published in the Krepling merchant portal (Checkout Studio), so the store's checkout page can show it
* Telling the merchant portal which published design the store shows (or why it could not show it)

What data is sent and when:
* When a shopper opens the checkout page, at most once every 30 seconds, the plugin asks Krepling services for the merchant's live published design. The request carries the merchant's Krepling services token (issued for the merchant's Merchant ID and Secret Key, with the site URL and plugin version) and the number of the design the store already has. No shopper data is sent
* When the store starts showing a new design, or cannot show one, it sends a receipt in the background: the design number and its fingerprint (digest), applied or rejected with a short reason code, the plugin version and the configured checkout display mode, again with the merchant's services token. No shopper data is sent
* Nothing is sent when the merchant has not connected the plugin (no Merchant ID / Secret Key)

Terms of Service:
* https://pay.krepling.com/terms-of-service/

Privacy Policy:
* https://pay.krepling.com/privacy-policy/

= Google Maps / Google Places =

What the service is used for:
* Address autocomplete and address details lookup in checkout flows

What data is sent and when:
* When a customer uses address search or autocomplete, the plugin sends the address query text, selected place or session identifiers, and optional country restriction data needed to return address suggestions and place details
* This data is sent only when the customer uses address lookup features

Terms of Service:
* https://maps.google.com/help/terms_maps.html
* https://cloud.google.com/maps-platform/terms

Privacy Policy:
* https://policies.google.com/privacy

= IPinfo (https://ipinfo.io) =

What the service is used for:
* IP-based country and location lookup used to help prefill or default country-related fields in parts of the checkout or signup flow

What data is sent and when:
* The request includes the visitor's IP address as part of the normal HTTP request to the IP lookup service
* This lookup is performed only when the plugin needs location information for that feature

Terms of Service:
* https://ipinfo.io/terms-of-service

Privacy Policy:
* https://ipinfo.io/privacy-policy

== Source Code ==

This plugin includes generated, compressed, or bundled front-end assets.

Public source repositories for bundled or generated assets used or shipped with this plugin:

* Plugin source repository:
  https://github.com/Krepling/krepling-pay-for-woocommerce

* assets/js/legacy-checkout/shared/utils.js
  Google libphonenumber source:
  https://github.com/google/libphonenumber

* assets/js/legacy-checkout/shared/intlTelInput-jquery.min.js
  assets/css/legacy-checkout/shared/intlTelInput.css
  intl-tel-input source:
  https://github.com/jackocnr/intl-tel-input

* assets/js/legacy-checkout/shared/inputmask.bundle.min.js
  Inputmask source:
  https://github.com/RobinHerbots/Inputmask

Build and development files for this plugin are available in the public plugin repository listed above.

== Installation ==

= Using the WordPress Dashboard =

1. Navigate to **Plugins → Add New**
2. Click **Upload Plugin**
3. Upload the `krepling-pay-for-woocommerce.zip` file
4. Click **Install Now**
5. Activate the plugin
6. Go to **WooCommerce → Settings → Payments**
7. Enable **Krepling Pay** and configure your credentials

= Using FTP =

1. Download the plugin ZIP file
2. Extract the `krepling-pay-for-woocommerce` folder
3. Upload it to `/wp-content/plugins/`
4. Activate the plugin from the WordPress Plugins menu
5. Configure it under **WooCommerce → Settings → Payments**

== Reverting to the Classic Cart and Checkout ==

1. If using a block theme:

   * Go to **Appearance → Editor → Pages**
   * Select Cart or Checkout
   * Click the Edit icon

2. If using a non-block theme:

   * Go to **Pages → All Pages**
   * Edit the Cart or Checkout page

3. Open the **List View**

4. Select the Cart or Checkout block

5. Click the **Transform** button

6. Choose **Classic Shortcode**

7. Save your changes

== Frequently Asked Questions ==

= Is this a standard WooCommerce payment gateway? =

No. Krepling Pay extends beyond a typical payment method by embedding login, account, and payment functionality directly into the checkout experience.

= Does this plugin store payment details? =

Payment data is handled through external services. The plugin is intended to avoid storing sensitive card data locally in WordPress.

= Can customers use saved payment methods? =

Yes. Customers can log in during checkout and use previously saved payment methods.

= How do I uninstall the plugin? =

Deactivate and delete the plugin from the WordPress Plugins page.

== Screenshots ==

1. Krepling Pay checkout interface
2. Customer login within checkout
3. Saved payment methods selection

== Changelog ==

= 1.3.13 =

* Checkout Studio: when the merchant publishes a checkout design in the Krepling merchant portal, the store's checkout page shows it (colours, fonts, corner radius, store header, section headings and order, pay button label, delivery instructions, custom text, trust badges, free-shipping progress, thank-you message), on the full-page checkout whatever display mode is set; withdrawing it brings the configured checkout back. Payments, totals, coupons, shipping and address search are unchanged
* Checkout Studio: the store checks every design before showing it and keeps its standard checkout if the design isn't valid or the checkout page uses the WooCommerce checkout block, and tells the merchant portal which design it shows
* Delivery instructions entered on the checkout are saved as the order's customer note
* Kora: the merchant portal's "What Kora knows" can count the products Kora can offer (published, not hidden from the catalogue, in stock, priced) and read the store's information pages that its menus link to
* Kora: the voice relay reads the catalogue with the store's own read key, so switching Kora off closes the catalogue to the page token; Kora's store answers are never kept by a page cache
* Kora: the catalogue the relay asks for is built once and reused until a product changes, and the portal's Re-sync reads it a page at a time
* Kora: a store that never chose where Kora appears keeps her on the checkout only after this update, as before; a store set up from now on starts with her on every page, the merchant portal's default

= 1.3.11 =

* Kora: the new storefront design (launcher, panel, Start, messages, composer), and the QR code and Paid in the chat; Kora answers aloud only when the shopper last spoke to her
* Kora: the checkout cue's currency, cart reads on stores in a subfolder or with plain permalinks, and pages with blocked storage are fixed
* Kora: the widget is split into parts and locked once it starts, so other scripts on the page can't change it

= 1.3.10 =

* Refunds: refund Krepling orders from WooCommerce (Refund via Krepling Pay); the money goes back to the shopper's card and the refund shows in the merchant portal

= 1.3.9 =

* Checkout: with the Inline display on the classic checkout, Krepling now shows inside the payment box instead of sliding in as a side sheet over the other payment methods
* Checkout: a verified email stays verified when WooCommerce refreshes the payment section (shoppers were asked to verify again)

= 1.3.8 =

* Settings: saving this page no longer undoes changes made in the Krepling merchant portal while it was open (for example the checkout display); only the fields you change here are saved over them

= 1.3.7 =

* Checkout: the card-type badge no longer covers the card number (it sits at the right of the field and stays put when an error shows)
* Checkout: a field's error is shown once, under that field, and the page scrolls to it (it was repeated under the cardholder name)
* Checkout: every field uses the same error border; on narrow screens the card number, expiry and security code fields stay level
* Settings: the checkout display note says carts with a subscription always use the full-page checkout

= 1.3.6 =

* The Kora button also keeps clear of prices, product names and footer links (controls first, then prices, then the rest, as far as the screen allows)
* On checkout, when the form reaches the Kora button's corner (tablet widths), Kora steps aside as she does on phones

= 1.3.5 =

* On phones the Kora button also keeps clear of the cart's quantity boxes and remove links

= 1.3.4 =

* Kora's text box is open when you open Kora, with a send button (the T button still hides it)
* Kora's chat keeps each reply in its own bubble, after the shopper's words that led to it
* On phones and small screens the Kora button moves up so it never covers the cart and checkout buttons

= 1.3.3 =

* Kora keeps talking after she adds or removes a product on the cart or checkout page (the cart updates in place; checkout reloads after she finishes speaking)
* Kora can read the cart: she can say what is in it and remove products she can't sell herself, such as subscriptions
* Kora asks how many to remove when there is more than one of a product in the cart
* When Kora is only on the cart and checkout pages, she no longer sends shoppers to product pages where she isn't available

= 1.3.2 =

* "Krepling-hosted page" on a store without a hosted checkout domain now shows the full-page checkout, instead of the WooCommerce form with a second Krepling form inside it

= 1.3.1 =

* Includes the compressed (WOFF2) checkout font files, so browsers no longer request missing fonts
* Demo bridge (demo sites only) no longer writes request tokens to the PHP error log
* When Kora adds or removes a product, the cart and checkout pages update straight away
* The Kora button no longer covers checkout fields: smaller and without its label on cart and checkout pages and on phones
* The One-time / Subscribe choice is hidden when the store has no Krepling plans
* "Use phone instead" is shown as a link, not with the theme's button style

= 1.3.0 =

* Connects to Krepling's production services by default
* Card fields load from Krepling's hosted card fields service and are tokenized by Krepling's secure payment service
* Saved cards and subscription renewals: renewals charge the subscription's current card; failed renewals mark the order Failed and the subscription On hold
* WooCommerce block checkout support and full-page checkout fixes
* Cart is emptied after a successful payment
* American Express card numbers are accepted in every checkout layout

= 1.2.0 =

* Added drawer (slide-in) and full-page checkout experiences
* Added checkout builder with configurable fields and server-side rules for discounts and free shipping
* Added Kora/Aria voice AI assistant on checkout pages
* Added subscription plans with recurring billing support in checkout
* Added branded order confirmation (order received) page
* Added Google Analytics tracking

= 1.1.0 =

* Added passwordless OTP login

= 1.0.0 =

* Initial release

== Upgrade Notice ==

= 1.3.13 =
Checkout Studio designs from the Krepling merchant portal, and Kora reads your catalogue and store pages more reliably.

= 1.3.7 =
Cleaner card fields and error messages at checkout.

= 1.3.6 =
The Kora button no longer covers prices, product names or the checkout form.

= 1.3.5 =
The Kora button keeps clear of every cart control on phones.

= 1.3.4 =
Kora opens ready to type, keeps her chat in order, and no longer covers the checkout button on phones.

= 1.3.3 =
Kora no longer stops talking after changing the cart, and can read and edit the cart by quantity.

= 1.3.2 =
Stores set to the Krepling-hosted page without a hosted domain show one checkout again.

= 1.3.1 =
Checkout fonts load without missing-file errors.

= 1.3.0 =
Connects to Krepling's production services, adds saved-card and subscription renewal fixes, and supports WooCommerce block checkout.

= 1.2.0 =
Adds drawer and full-page checkout experiences, checkout builder, subscription plans, voice AI assistant, and a branded order confirmation page.

= 1.1.0 =
Adds passwordless OTP login.

= 1.0.0 =
Initial release
