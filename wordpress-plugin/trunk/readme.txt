=== TekAutomations MSP Quote Estimator ===
Contributors: tekautomations
Tags: msp, pricing calculator, quote, managed services, it support
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A managed IT price estimator for your site. Visitors pick a headcount and a plan and see a monthly price, using the prices you set.

== Description ==

Put a price on your managed services page without publishing a fixed quote. A visitor sets how many people they have, picks one of your plans, and sees a monthly price or a price range. The button brings them to your contact page.

* Up to four plans, each with your own price per user.
* Optional price per server and monthly minimum.
* Show one price, or a range of 10% or 20% each way.
* The button can go to a page, an email address or a phone number.
* Light or dark, in your own color. It takes the font of your theme.
* Works with the keyboard and on phones.

The plans it starts with are examples. Replace them with your own prices before you publish.

= What your contact form receives =

When the button goes to a page, the address gets `users`, `servers`, `plan` and `estimate` added to it. A form that can fill fields from the address can pick them up. The plugin itself does not store or send anything.

= Privacy =

The plugin sets no cookies, stores nothing about visitors and makes no requests to other servers. All of it runs from your own site.

== Installation ==

1. Upload the zip under Plugins, Add New, Upload Plugin, and activate it.
2. Edit a page and add the "MSP Quote Estimator" block.
3. Put in your plans, prices and contact page in the block settings.

In the classic editor or a page builder, use the shortcode:

`[msp_quote_estimator plans="Essentials: 110 | Complete: 150" link="https://example.com/contact/" server="80" minimum="500"]`

== Frequently Asked Questions ==

= What price per user should I use? =

One that covers your tools and tech hours at the margin you need. A free calculator for that is at https://tekautomations.com/msp-pricing-calculator/

= Can I take the credit line off? =

It is off unless you turn it on.

= Which shortcode options are there? =

plans, link, server, minimum, range (0 to 50), max, currency, title, button, note, theme (light or dark), accent (a color like #0b7056) and credit (true or false).

= Is the widget translated? =

The settings can be translated. The labels visitors see, such as "People who use a computer", are in English for now. You can change the heading, button and small print.

== Screenshots ==

1. The estimator on a light page, with three example plans and a price range.
2. The same estimator with the dark theme.

== Changelog ==

= 1.0.0 =
* First version.
