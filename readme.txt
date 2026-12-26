=== Sahdev Chat – AI Chatbot & Live Chat for Customer Support and WooCommerce ===
Contributors: sahdevapp
Tags: live chat, ai chatbot, ai chat, customer support, woocommerce
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI chatbot and live chat that answers visitors, checks WooCommerce order status and hands hard questions to your team.

== Description ==

Sahdev Chat is an AI live chat for your website. It answers visitors from the questions, notes and pages you give it, and hands what it cannot answer to your team in an inbox. With your approval it can also read order details from your WooCommerce database, after it checks who is asking.

This plugin puts the chat bubble on your WordPress site. You do not need to edit your theme or paste code.

* Paste your bubble key under Settings › Sahdev Chat.
* Press Check to see that the key works and that your site is one of the bubble's websites.
* Show the bubble on every page, or on every page except the ones you list (such as /checkout).
* Hide it from signed-in administrators if you like.
* Store data: the chat can read an order's status, items and tracking from WooCommerce through this plugin, so your database never opens to the internet. Sahdev Chat's requests are signed with your bridge secret, run read-only, and only checked SELECTs run. With WordPress's own database login the plugin allows only WooCommerce orders: the order tables and, for older stores that keep orders in WordPress's posts tables, only the order rows there. Pages, posts, users, settings and everything else are refused. For other data, give it a separate MySQL user that can only SELECT.
* Signed-in customers: the bubble tells Sahdev Chat who is signed in, signed with your bubble's sign-in secret, so customers can ask about their own orders without proving who they are again.

The plugin itself is free. You need a Sahdev account to make a bubble: [sahdev.app](https://sahdev.app/register?product=chat). AI answers use credits from your Sahdev balance; see [Sahdev Chat pricing](https://chat.sahdev.app/pricing).

The plugin has no ads and no tracking, and it keeps nothing about your visitors in WordPress.

== External services ==

This plugin connects to Sahdev Chat, a service run by Sahdev at sahdev.app, to show the chat bubble. It is needed for the plugin to do anything.

* On every page where the bubble shows, the visitor's browser loads the bubble's script from https://sahdev.app/chat-widget.js. The bubble then talks to https://sahdev.app/api/chat/v1/. It sends your bubble key and the page's address, and, when the visitor uses the chat, their messages and any name or email address they type.
* When you press Check on the settings page, your site asks https://sahdev.app/api/chat/v1/(your key)/config once. It sends your bubble key and your site's address.
* Only if you paste a bridge secret: Sahdev Chat calls this site's address /wp-json/sahdev/v1/bridge to read store data you approved in Sahdev Chat (such as one order's status when a customer asks). The plugin sends back only the rows asked for, at most 50.
* Only if you paste a sign-in secret: for a signed-in customer, the bubble sends their WordPress user ID and email address to Sahdev Chat with their messages, signed so it cannot be faked.
Nothing is sent at any other time.

Sahdev's terms of use: https://sahdev.app/terms
Sahdev's privacy policy: https://sahdev.app/privacy

== Installation ==

1. In WordPress, go to Plugins › Add New Plugin and search for "Sahdev Chat".
2. Install and activate it.
3. Sign in at sahdev.app, open Chat bubbles under Sahdev Chat, and copy your bubble's key (it starts with pub_).
4. In WordPress, open Settings › Sahdev Chat, paste the key and save.
5. Press Check. If it says your site is not one of the bubble's websites, add your domain to the bubble in Sahdev Chat.

== Frequently Asked Questions ==

= Does Sahdev run code on my site? =

No PHP, JavaScript or other code from Sahdev runs on your server, and the plugin never downloads code. The store data part (the bridge) is off until you paste a bridge secret, and then it only reads:

* It answers only requests signed with your bridge secret (HMAC-SHA256), each one once, within 5 minutes.
* It runs a single SELECT and nothing else. It refuses writes (INSERT, UPDATE, DELETE, DROP and the like), several statements, comments, variables, file access (INTO OUTFILE, LOAD_FILE), SLEEP, locks and MySQL's system databases, before the database sees the query. Every value is bound, never pasted into the SQL.
* The database session is set to read-only, stops after 5 seconds and returns at most 50 rows.
* With WordPress's own database login, it reads only the WooCommerce order tables; any other table, such as users or options, is refused. Older stores keep orders in WordPress's posts and postmeta tables: there it reads only the rows of orders and refunds, never pages, posts, drafts or private content. For other data you give it a separate MySQL user that can only SELECT.
* The lookups it answers are the ones you approved in Sahdev Chat. Sahdev's AI may suggest a lookup, but none runs for visitors until you approve it, and an approved lookup still goes through every check above.

= Is the bubble key a secret? =

No. It is in your pages for every visitor, as with any chat widget. The bubble only answers on the websites you list for it in Sahdev Chat.

= The bubble does not show. What do I check? =

Press Check under Settings › Sahdev Chat. Also make sure "Show the chat bubble" is on, that the page is not on your list of pages without the bubble, and that you did not hide it from administrators while signed in as one. If your site sends a Content-Security-Policy header, allow https://sahdev.app in script-src, style-src and connect-src.

= Does it slow my site down? =

The script loads at the end of the page and does not hold up the page.

= Can the chat sign in my logged-in customers? =

Yes. In Sahdev Chat, open your bubble's menu › Make sign-in secret, and paste it under Settings › Sahdev Chat › Sign-in secret.

= Can the chat change anything in my database? =

No. Every request runs in a read-only database session, only single SELECTs that pass Sahdev's checks run, and with WordPress's own login only the WooCommerce order tables can be named.

= My host blocks remote MySQL. Does the store data still work? =

Yes. That is what the plugin's bridge is for: Sahdev Chat calls your website, and the plugin reads MySQL locally.

== Screenshots ==

1. Settings › Sahdev Chat: the bubble key, where it shows, store data, signed-in customers, and the Check button.
2. The chat bubble on a website, answering a customer about their order.

== Changelog ==

= 1.1.5 =
* Fixed: signed-in visitors get the chat bubble again on sites that fill in the sign-in secret.

= 1.1.4 =
* A longer plugin name and a clearer description. Nothing else changes.

= 1.1.3 =
* Store data: with WordPress's own login, the posts and postmeta tables now give only the rows of orders and refunds.
* The settings page loads its styles from a stylesheet.

= 1.1.2 =
* The store data bridge now uses WordPress's own database class and keeps its used request codes as transients.

= 1.1.0 =
* Store data: the plugin is now the bridge for Sahdev Chat's database lookups (WooCommerce order tables with WordPress's own login, or any table with a separate read-only user).
* Signed-in customers are verified for the chat with the bubble's sign-in secret.

= 1.0.0 =
* First release: bubble key, on and off, hide from administrators, pages without the bubble, and the Check button.

== Upgrade Notice ==

= 1.1.0 =
Connect your store's orders and signed-in customers to the chat, with no file to upload.

= 1.0.0 =
First release.
