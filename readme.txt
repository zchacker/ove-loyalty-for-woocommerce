=== OVE Loyalty ===
Tags: woocommerce, loyalty, rewards, points, wallet
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.5.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Connect WooCommerce to OVE to award loyalty points or stamps and offer Apple Wallet and Google Wallet cards after payment.

== Description ==

OVE Loyalty connects a WooCommerce store to the OVE loyalty service. OVE calculates rewards using the merchant's loyalty program and hosts the page where customers can add their card to Apple Wallet or Google Wallet.

* Synchronize paid orders to award points or stamps.
* Show the reward and wallet button on the order confirmation page.
* Let signed-in customers with a recorded purchase open their card from My Account.
* Send the wallet link to the order billing email using the configurable OVE Loyalty Card email.
* Synchronize full and supported partial refunds so OVE can adjust the qualifying purchase and any rewards earned.

An active OVE merchant account and loyalty program are required. OVE is a separate service and may require a paid subscription. Visit the [OVE website](https://ovemenu.com/) for information and contact options.

== Installation ==

1. Install and activate WooCommerce and OVE Loyalty.
2. Open WooCommerce > OVE Loyalty in WordPress.
3. In your OVE merchant account, generate a store connection key and save it in the WooCommerce settings.
4. Confirm a test order payment and verify the loyalty result. The connection must be active and the order must include a supported currency and a valid customer phone number.
5. To configure the card email, open WooCommerce > Settings > Emails > OVE Loyalty Card.

== External service and data ==

OVE is the merchant loyalty service used to connect the store, record purchases and refunds, calculate loyalty rewards, and issue wallet card links. The merchant explicitly connects the store using an OVE connection key. The production API is hosted at [app.ovemenu.com](https://app.ovemenu.com/). See the [OVE Privacy Policy](https://ovemenu.com/privacy-policy/) and [OVE Terms of Service](https://ovemenu.com/terms/).

* When connecting, the plugin sends the store name, site URL, installation identifier, platform, and connection key to OVE. The plugin stores the issued store credential in WordPress.
* When synchronizing a paid order, it sends the order ID, payment time, currency, eligible product amount, and customer name, phone number, and email if available.
* When synchronizing a refund, it sends the order and refund IDs, refund time, currency, eligible refund amount, and whether the order was fully refunded.
* When looking up a purchase or opening a wallet button, it sends the order ID and store credential. Customers who follow the wallet link visit OVE and may proceed to their chosen wallet provider.
* When disconnecting, it sends the store credential so OVE can revoke it. Disconnecting does not delete the merchant's existing data in OVE.

== Frequently Asked Questions ==

= Does the customer need an account to add a card? =

Guest customers can open the card from their paid order confirmation or their OVE Loyalty Card email. My Account requires the customer to be signed in to WooCommerce and to own a recorded paid order.

= How are partial refunds handled? =

Allocate refund amounts to order items in WooCommerce when a refund includes tax, shipping, or fees. OVE uses the eligible product portion to adjust loyalty rewards.

= Where can I preview the wallet email? =

Open the OVE Loyalty Card entry under WooCommerce > Settings > Emails. Native preview and test send are available when the WooCommerce email improvements feature is enabled.

== Changelog ==

= 0.5.6 =
* Added a Settings link on the WordPress Plugins screen.

= 0.5.5 =
* Prepared WordPress.org directory documentation and refined request handling for submission.
* Includes payment and refund synchronization, wallet access, and the WooCommerce wallet email.
