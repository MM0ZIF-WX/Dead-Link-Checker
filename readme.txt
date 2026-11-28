=== Dead Link Checker & Replacer ===
Author: Marcus Hazel-McGown - MM0ZIF - https://mm0zif.radio
Tags: broken links, dead links, link checker, 404, url replacer
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically scans your WordPress posts and pages every 24 hours for dead links, lists them in your dashboard, and lets you replace any broken URL directly.

== Description ==

Dead Link Checker & Replacer keeps your WordPress site free of 404s and broken external or internal links:

* **Automatic 24-Hour Scans**: Uses WP-Cron (`dlc_every_24_hours`) to scan published posts, pages, and custom post types every 24 hours with chunked batch processing to prevent PHP timeouts.
* **Manual Scan Anytime**: Trigger a batched "Scan Now" with a live progress bar from **Dead Links** in the WordPress admin sidebar.
* **Inline URL Replacement**: Click **Change URL** next to any broken link to enter a new destination URL, optionally verify that the new URL responds cleanly, and update either that post or all posts containing the broken URL.
* **Filter, Search & Bulk Actions**: Filter by Broken, Fixed, or Ignored status, search by URL/anchor text/post title, recheck links on demand, or ignore false positives.
* **Optional Email Alerts**: Receive an email summary after the 24-hour scan whenever broken links are detected.

== Installation ==

1. Copy the plugin folder into `/wp-content/plugins/dead-link-checker/`, or compress the folder into a `.zip` and upload it via **Plugins > Add New > Upload Plugin**.
2. Activate **Dead Link Checker & Replacer** from the **Plugins** menu.
3. Open **Dead Links** in the WordPress admin sidebar to view detected links, run an immediate scan, or adjust settings.
