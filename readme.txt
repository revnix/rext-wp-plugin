=== Rext AI Publisher ===
Contributors: wpgrithq, rextai
Tags: ai, content, publishing, automation, seo
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Seamlessly publish AI-generated content from Rext AI directly to your WordPress site with full SEO support.

== Description ==

**Rext AI Publisher** connects your WordPress site to [Rext AI](https://rext.ai), enabling seamless content publishing from the Rext AI platform. Create, schedule, and manage AI-generated content directly from Rext AI with full support for categories, tags, featured images, and SEO metadata.

= Key Features =

* **Secure API Integration** - Industry-standard authentication with auto-generated API keys
* **Full Post Management** - Create, edit, and delete posts remotely
* **Draft Pages** - Save pages as drafts for you to check and publish yourself, only when you allow it
* **Media Support** - Upload images directly or import from URLs
* **SEO Integration** - Works with Yoast SEO, Rank Math, All in One SEO, and SEOPress
* **Structured Data** - Adds the structured data Rext AI builds for a post, or for a page it created, to that page's head, only when no SEO or schema plugin is active
* **Activity Logging** - Track all API activity with detailed logs
* **Granular Permissions** - Control exactly what actions Rext AI can perform

= Supported SEO Plugins =

Rext AI Publisher automatically detects and integrates with these popular SEO plugins:

* Yoast SEO
* Rank Math
* All in One SEO
* SEOPress

When publishing content, SEO metadata (focus keyword, meta title, meta description, canonical URL) is automatically saved to your active SEO plugin.

= REST API Endpoints =

The plugin provides a comprehensive REST API for content management:

* **Connection** - Verify and manage the integration
* **Posts** - Create, read, update, and delete posts
* **Pages** - Create a page as a draft, read its status, and update or trash it while it is a draft
* **Media** - Upload files and sideload from URLs
* **Taxonomies** - Manage categories, tags, and authors
* **SEO** - Get and update SEO metadata

= Requirements =

* WordPress 5.6 or higher
* PHP 7.4 or higher
* A Rext AI account ([sign up here](https://rext.ai))

== Installation ==

1. Upload the `rext-ai-publisher` folder to the `/wp-content/plugins/` directory
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to **Rext AI** in the admin menu
4. Copy your Site URL and API Key
5. In Rext AI, add a new WordPress connection and paste your credentials
6. Start publishing content!

= Manual Installation =

1. Download the plugin zip file
2. Go to **Plugins > Add New** in WordPress
3. Click **Upload Plugin** and select the zip file
4. Click **Install Now** and then **Activate**

== Frequently Asked Questions ==

= How do I get an API key? =

An API key is automatically generated when you activate the plugin. You can find it in **Rext AI > Settings** in your WordPress admin.

= Can I regenerate my API key? =

Yes! Go to **Rext AI > Settings** and click the "Regenerate" button. Note that this will disconnect any active integrations until you update the key in Rext AI.

= Which SEO plugins are supported? =

We support Yoast SEO, Rank Math, All in One SEO, and SEOPress. The plugin automatically detects which one is active on your site.

= Is HTTPS required? =

While not strictly required, we strongly recommend using HTTPS for secure API communication. The plugin will show a warning if you're not using HTTPS.

= Can I control what Rext AI can do? =

Yes! The Permissions section in settings lets you enable or disable specific actions like creating posts, editing posts, uploading media, and managing taxonomies.

= Can Rext AI add pages to my site? =

Only if you turn on "Allow Rext AI to save pages" in the Permissions section. It is off by default. Every page Rext AI creates is saved as a draft, so you check it and publish it yourself in WordPress. Rext AI can change such a draft until then. It never changes a page that is published or that you made yourself.

= Is my data secure? =

Yes. The plugin uses:

* Secure API key authentication
* Rate limiting to prevent abuse
* Optional request signatures for additional security
* HTTPS recommended for all communications

= How do I view activity logs? =

Go to **Rext AI > Activity Log** to see all API activity. You can filter by level (info, warning, error) and export logs to CSV.

== Screenshots ==

1. **Settings & API Configuration** : Real-time connection status with live post and log counters, one-click copy buttons for Site URL, API Key, and REST API endpoint.
2. **Permissions & SEO Integration** : Granular controls over post/media capabilities, automatic detection of active SEO plugins (e.g., Yoast SEO, Rank Math), and a built-in quick start setup guide.
3. **Activity Log & Audit Trail** : Complete logging of all incoming API requests and sync operations with status filters, expandable payload details, and CSV export.
4. **Published Content Dashboard** : Centralized view of all articles synced from Rext AI with status filters (Published, Draft, Pending), sync timestamps, and quick edit/view actions.

== Changelog ==

= 1.2.0 =
* Rext AI can save a page to your site as a draft, with its featured image and SEO fields. It can't create a page that is live
* Rext AI can update or put in the trash only a page that it created itself and that is still a draft. Your own pages, copies you make, and every page that is published, scheduled, private, waiting for review or in the trash stay as they are. It never deletes a page for good
* Rext AI can tell that you worked on its draft since it last read it, and then leaves the draft as it is instead of writing over your work
* When Rext AI sends a new page again because the answer to the first try was lost, no second draft is made
* New permission "Allow Rext AI to save pages", off by default. While it is off, Rext AI can't create, update or trash a page. Posts work as before
* The API reports that pages are supported, that they are protected this way and whether the site allows them, and gives a page's status, its address and when it was last saved. It tells a page in the trash from a deleted one, and says when a scheduled page goes live
* Rext AI can send the structured data (JSON-LD) of a page that it created, while the page is a draft: what service the page is about, or what business. The plugin checks it against a fixed list of fields and prints it in the head of that page once you publish it. It holds no address of the page, no person, no rating and no review
* Rext AI can change the author of a post it updates, to a user of your site who can write posts. A post keeps its author when Rext AI names none, or one your site doesn't have
* Rext AI can take the categories away from a post it updates. WordPress then files the post under your default category
* An update changes only what Rext AI sends. Everything else of the post stays exactly as it is, such as an embed or a script you added to its text. Before, any update could remove those
* A post that Rext AI puts in the trash has its whole text again when you restore it, such as an embed or a script you added. Before, those were gone
* Backslashes arrive on your site as they were written, for example in code samples and Windows paths, also in an image's alternative text, title, caption and description. Before, they were taken away. A post that is on your site already is put right when Rext AI sends its text again
* A post or page whose template your theme no longer has can be updated. Before, the update stopped half way
* A draft without a date that is scheduled through the API waits for its date. Before, it was published at once
* The API reports that changing the author, taking the categories away and keeping what isn't sent are supported
* Your site takes the 100 requests a minute from Rext AI that the plugin allows. Before, one request could count as up to six, and the minute started again with each one, so a site that got many posts at once turned some away. A request over the limit is now told in how many seconds it can come back
* The activity log has one line for a request that is refused or comes with a wrong API key. Before, it could have up to six, and reading a post could write "Permission denied" for a delete though nobody had tried to delete anything
* The plugin can be on your site in two folders, for example when it was first installed from a downloaded file. Only one copy runs: activating the newer one switches the other off, with the same API key and permissions. Before, that was a fatal error
* Deleting an older copy while this one is active keeps the API key, the permissions, the activity log and what is stored with the posts. So does deleting this one while another is there. Before, they were removed

= 1.1.0 =
* Rext AI can send an article's structured data (JSON-LD) with a post update. The plugin checks it against a fixed list of fields, stores it with the post and prints it in the head of that post's own page
* Nothing is printed for a private, scheduled or password-protected post, or while Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework, Slim SEO, Schema & Structured Data for WP or Schema Pro is active
* The API reports that this is supported, and lists the address of each author's page
* Added automated tests for developers

= 1.0.0 =
* Initial release
* Full REST API for content management
* Support for Yoast SEO, Rank Math, All in One SEO, and SEOPress
* Media upload and sideload functionality
* Activity logging with export
* Granular permission controls

== Upgrade Notice ==

= 1.2.0 =
An update from Rext AI no longer removes what you added to a post, such as a video, and backslashes in code samples arrive as written. Adds draft pages, off until you turn on "Allow Rext AI to save pages".

= 1.1.0 =
Adds an article's structured data to its page when no SEO or schema plugin is active.

= 1.0.0 =
Initial release of Rext AI Publisher.

== Development ==

The tests use WordPress's own PHPUnit test suite. With Docker running, this is all it takes:

`bin/test.sh`

It starts its own database, downloads WordPress and the test suite into `.wp-tests`, runs the tests and removes its containers. Name a PHP and a WordPress version to test others, and set `WP_MULTISITE=1` for a network of sites:

`bin/test.sh 7.4 5.6`
`WP_MULTISITE=1 bin/test.sh 8.5 latest`

Anything after the two versions goes to PHPUnit, such as `--filter json_ld`. Delete `.wp-tests` to download a newer WordPress.

Without Docker, with PHP, Composer and a MySQL server (the database named here is emptied by the tests):

`composer install`
`bin/install-wp-tests.sh wordpress_test root root localhost latest`
`vendor/bin/phpunit`

The tests and their tools are marked in `.gitattributes` to stay out of a release, so build the zip with git:

`git archive --format=zip --prefix=rext-ai-publisher/ --output=rext-ai-publisher.zip HEAD`

== Privacy Policy ==

Rext AI Publisher connects your WordPress site to the Rext AI platform. When using this plugin:

* Your site URL and connection status are shared with Rext AI
* Content published through the API is stored on your WordPress site
* Activity logs are stored locally and can be exported or deleted

For more information, please review the [Rext AI Privacy Policy](https://rext.ai/privacy).

== Support ==

For support, please visit:

* [Documentation](https://docs.rext.ai/wordpress)
* [Support Forum](https://wordpress.org/support/plugin/rext-ai-publisher)
* [Contact Us](https://rext.ai/contact)
