=== Dead Link Checker & Replacer ===
Author: Marcus Hazel-McGown - MM0ZIF - https://mm0zif.radio
Tags: broken links, dead links, link checker, 404, url replacer
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically scans your WordPress posts and pages every 24 hours for dead links, lists them in your dashboard, and lets you replace any broken URL directly.

== Description ==

Dead Link Checker & Replacer keeps your WordPress site free of 404s and broken external or internal links:

* **Automatic 24-Hour Scans**: Uses WP-Cron (`dlc_every_24_hours`) to scan published posts, pages, custom post types, post excerpts, and WordPress navigation menus every 24 hours with chunked batch processing to prevent PHP timeouts. WP-Cron runs when the site receives visits, so the timing is approximate rather than exact.
* **Manual Scan Anytime**: Trigger a batched "Scan Now" with a live progress bar from **Dead Links** in the WordPress admin sidebar. Manual and automatic scans can no longer overlap: a second scan waits until the first has finished.
* **Inline URL Replacement**: Click **Change URL** next to any broken link to enter a new destination URL, optionally verify that the new URL responds cleanly, and update either that post/menu item or all matching posts & menus. "Replace across all posts" only rewrites confirmed-broken links; links you ignored, or that are only "needs review", are left alone.
* **Domain Ignore List**: Exclude entire domains (including subdomains) in **Settings** or click **Ignore Domain** directly from any detected link row.
* **Filter, Search & Bulk Actions**: Filter by Broken, Fixed, or Ignored status, search by URL/anchor text/post title, recheck links on demand, or ignore false positives.
* **Optional Email Alerts**: Receive an email listing newly confirmed broken links. Each link is emailed once, and only after it has failed on two separate scans (at least 6 hours apart). The email lists the first 25 links and says how many more there are.
* **Needs Review Tab**: Links that return 403/429/5xx errors or time out are listed separately, because many sites block automated checks. Only confirmed-dead links (404, 410, or a domain that does not resolve) are reported as Broken.

== Installation ==

1. Copy the plugin folder into `/wp-content/plugins/dead-link-checker/`, or compress the folder into a `.zip` and upload it via **Plugins > Add New > Upload Plugin**.
2. Activate **Dead Link Checker & Replacer** from the **Plugins** menu.
3. Open **Dead Links** in the WordPress admin sidebar to view detected links, run an immediate scan, or adjust settings.

== Changelog ==

= 1.2.1 =
* New: A quiet footer credit at the bottom of the Detected Links and Settings pages, with the plugin version, the author, and the download link.
* New: Scan lock — a manual "Scan Now" and the automatic 24-hour scan can no longer run at the same time and corrupt each other's progress. A manual scan that finds one already running waits instead of starting over it.
* Fix: Manual scan progress is now kept server-side instead of trusting the offset and counters sent by the browser.
* Fix: "Replace across all posts" now only rewrites confirmed-broken links, so it no longer changes links you ignored or that are only "needs review".
* Fix: Replacing a URL that is no longer in the post content now says so plainly instead of reporting a silent success.
* Fix: A redirect loop (a 3xx response after the redirect limit) is now listed as "needs review" instead of being recorded as a working link.
* Fix: Pruning now only removes records for links that were actually checked in this scan. Switching off internal/external checking, or ignoring a domain, no longer deletes the records for those links unseen.
* Fix: "Restore" / "Mark as broken" can no longer resurrect a Fixed record as Broken; it only applies to Ignored records.
* Fix: Trashing a post now removes its link records, as deleting it already did.
* Fix: A link that breaks again after being fixed no longer keeps pointing at the old replacement URL.
* Fix: An unrecognised bulk action no longer redirects with a "Bulk action completed" notice.
* Fix: mark_fixed() now returns false when the record does not exist, instead of reporting success.

= 1.2.0 =
* New: "Needs review" status for inconclusive results (403, 429, 5xx, timeouts, TLS errors). Only 404, 410 and DNS failures are reported as Broken.
* New: Transient failures (timeouts, connection errors, 5xx) are retried once before a result is recorded.
* New: Email alerts list only newly confirmed broken links, send each link once, and wait until it has failed on two separate scans.
* New: URL check results are cached for the duration of a scan, including across AJAX and cron batches, so a URL used in many posts is requested once.
* Change: Manual rechecks and "Verify new URL" always make a live request. Verification only blocks on a confirmed-dead URL.
* Change: The database upgrade now runs on every request type (including WP-Cron) instead of admin only.
* Database: adds fail_count and notified columns.
