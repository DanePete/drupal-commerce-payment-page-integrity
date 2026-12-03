# Commerce Payment Page Integrity

Script inventory, authorization, a Content-Security-Policy built from the
authorized inventory, and change and tamper detection for Drupal Commerce
payment pages: the controls PCI DSS 4.0.1 asks for in requirements 6.4.3 and
11.6.1, inside Drupal, with the evidence an assessor asks for.

- [Introduction](#introduction)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Usage](#usage)
- [What this covers for your assessor, and what it does not](#what-this-covers-for-your-assessor-and-what-it-does-not)
- [Architecture](#architecture)
- [API](#api)
- [Performance](#performance)
- [Troubleshooting](#troubleshooting)
- [FAQ](#faq)
- [Maintainers](#maintainers)


## Introduction

E-skimming ("Magecart") attacks add or alter JavaScript on the page where a
customer types card data, so the card number is copied to the attacker as it
is typed. Since 31 March 2025 two PCI DSS 4.0.1 requirements address this. They
apply to merchants assessed against them (SAQ A-EP, SAQ D or a Report on
Compliance) whose own page holds the payment form, or embeds the payment
provider's form in an iframe. SAQ A has neither requirement, but asks you to
confirm your site is not susceptible to script attacks; see
[What this covers](#what-this-covers-for-your-assessor-and-what-it-does-not).

- **6.4.3**: every script on a payment page is authorized, its integrity is
  assured, and it is in an inventory with a written business or technical
  justification.
- **11.6.1**: a change- and tamper-detection mechanism alerts personnel to
  unauthorized changes to the security-impacting HTTP headers and to the
  scripts of payment pages *as received by the browser*, at least weekly.

This module does that for Drupal Commerce:

- It **inventories** every script on the checkout order information, review
  and payment steps, the add-payment-method form, and any other route you
  mark: Drupal library files, external scripts and
  inline scripts, with source, content hash, the libraries that declare it,
  the pages it is on, and when it was first and last seen.
- A user with the dedicated permission **authorizes** each one with a written
  justification; who decided and when is recorded, and so is the exact
  content version authorized.
- It sends a **Content-Security-Policy** on payment pages, report-only first,
  then enforced, built from the authorized inventory: only authorized script
  elements get the response's nonce, authorized inline scripts are allowed by
  their hash, and `'strict-dynamic'` lets authorized scripts (Drupal's AJAX, a
  payment SDK) load what they need. Local scripts are pinned with
  **Subresource Integrity** to the content that was authorized, so a modified
  file is refused by the browser; external ones can be pinned too.
- It **detects changes**: customer page views, AJAX responses and a
  scheduled check that requests each payment page over HTTP as a signed-in
  customer with a cart, once per payment gateway, all feed the inventory,
  which alerts on new, changed, removed and rejected scripts; the check also
  compares the security headers received with an accepted baseline and
  confirms the policy arrived. Browsers report policy violations to a
  hardened endpoint.
- It **alerts** by email and in the log, records responses to alerts, keeps a
  tamper-evident history (including every change to its own settings, with
  a critical alert when one weakens the protection), and **exports evidence**
  (inventory, change history, alerts and responses, violation reports, page
  baselines) as CSV or JSON.

It works on its own, or merges its policy into the one the
[Content-Security-Policy](https://www.drupal.org/project/csp) module manages.


## Requirements

- Drupal 11.3 or later, or Drupal 12; PHP 8.3 or later.
- [Commerce](https://www.drupal.org/project/commerce) 3.3 or later, or 4.x
  (which Drupal 12 needs): Checkout and Payment.
- For the scheduled check: cron, and the PHP curl extension to fetch external
  scripts safely (without it the check still runs, but does not download
  external scripts).
- Optional: [Content-Security-Policy](https://www.drupal.org/project/csp) 2.2
  or later, and Drush 13.7 or later for the commands.


## Compatibility

Built to work on any Drupal Commerce site, not a particular stack. What was
tested is listed in each line; the rest is expected to work by design.

- **Payment gateways:** any, by design. Payment pages are found by checkout
  step and by the payment pane on a step, never by gateway, and a gateway's
  JavaScript is inventoried like any other script. That covers card fields in
  the page (Stripe, Braintree, Authorize.net and others), hosted fields in an
  iframe, and offsite redirects (PayPal, Mollie and others). The scheduled
  check renders each payment step once per gateway the cart can use, with
  that gateway selected, because many gateways add their form or SDK only
  then (Stripe's review step does); a step whose payment form did not render
  is reported as *checked only in part*, never as passing. Tested with
  Commerce's example onsite and offsite redirect gateways, the manual gateway,
  and a test gateway whose review pane appears only when it is selected. No
  real gateway was run: that would need sandbox credentials.
- **Checkout flows and stores:** any flow plugin and any custom step; a step
  holding a payment pane is a payment page wherever it sits. The check makes
  one cart per checkout flow, from a product that resolves to it; for a flow
  no product resolves to (a second flow chosen by custom code), it puts the
  cart of the first product on that flow, so its pages are still requested
  as customers who reach it would see them. Tested with two flows.
- **Drupal and Commerce versions:** tested on Drupal 11.4 with Commerce 3.3
  (PHP 8.4), and on Drupal 12 beta with Commerce 4.x-dev (PHP 8.5): the
  whole suite, unit, kernel, functional and browser tests. Claro and Olivero
  are not in Drupal 12 core, so there the browser tests use Default Admin and
  Stark, and the one test that checks Claro's table scroll cue is skipped.
  Drupal 11.3 and PHP 8.3 are expected to work and were not run. Commerce 4.x
  is a development branch until it has a release.
- **Databases:** MySQL/MariaDB, PostgreSQL and SQLite, through the database
  API only. Tested on MariaDB and SQLite (the MariaDB run found a key that
  was longer than its column); the drupal.org pipeline is set up to run the
  suites on PostgreSQL too, which was not run locally.
- **Themes:** any storefront theme (tested with Stark and Olivero) and any
  admin theme (tested with Claro and Default Admin). Admin screens are core
  tables and forms; the module's small stylesheet only adds polish. Right to
  left languages are tested.
- **Languages:** every string is translatable. Alerts and history are kept in
  English as evidence (exports show them as recorded) and are shown on screen
  in the reader's language; alert emails use the site's default language.
  Screens show times in the user's time zone; exports use UTC (ISO 8601).
  Nothing depends on a country, currency or card network.
- **Hosting:** no host-specific code, nothing written to disk (exports
  stream), read-only code directories are fine. The scheduled check needs the
  server to reach the storefront's public address (https, or http where the
  site has no certificate); set the
  storefront base URL when cron runs from the command line. Behind a CDN or
  proxy the check sees what passes through it, which is the point. If the
  host blocks that request, the check fails with a critical alert that says
  so. JavaScript files served from a CDN through core's file URL generator
  are recognized as the local files they are; list any other address that
  serves the site's files under *Other addresses that serve this site's
  files*. Behind a CDN or load balancer, set Drupal's `reverse_proxy`
  settings, or every browser's reports count against the edge's few
  addresses (see Troubleshooting).
- **Optional modules:** the Content-Security-Policy module (the policies are
  merged; tested with and without it) and Drush (the commands; nothing else
  needs it).
- **Multisite:** each site has its own settings, inventory and history.
- **Decoupled storefronts:** only payment pages Drupal renders are covered. A
  checkout rendered by a separate front end needs its own policy and
  monitoring.


## Installation

Install as you would normally install a contributed Drupal module. See
[Installing Modules](https://www.drupal.org/docs/extending-drupal/installing-modules).

```
composer require drupal/commerce_payment_page_integrity
drush en commerce_payment_page_integrity
```

Installing sends no policy and blocks nothing: the module starts in
*inventory only* mode. In every mode, payment pages are kept out of the page
cache and rendered without BigPipe, so each script is seen as the browser
gets it, and the scheduled check runs from the start.


## Configuration

Settings are at **Commerce » Configuration » Payment » Payment page
integrity » Settings** (`/admin/commerce/config/payment/page-integrity/settings`).

1. **Permissions.** Give them to the people who do the work:
   - *View payment page integrity records*: read everything and download the
     evidence. Suitable for an assessor.
   - *Authorize payment page scripts* (restricted): authorize, reject and
     revoke scripts.
   - *Respond to payment page integrity alerts* (restricted): acknowledge and
     resolve alerts, run the check on demand (administrators can run it too).
   - *Administer payment page integrity* (restricted): settings, policy mode,
     header baselines.
2. **Alert recipients**, under *Alerts*. Without any, alerts go to the site
   email address.
3. **Storefront base URL**, under *Change and tamper detection*: the address
   customers use (for example `https://shop.example.test`). The check
   requests the pages there, through any proxy or CDN in front of the site.
   It is required when cron runs from the command line, unless Drush is
   given the address with `--uri`, and when cron runs in visitors' requests
   (automated cron) on a site without `trusted_host_patterns`: a visitor
   chooses that request's address, so the check does not use it.
4. **The check's carts.** The check needs a purchasable product for each
   checkout flow; it uses the first one that resolves to the flow unless you
   choose one under *Checkout payment pages*. It signs in as an account it
   creates (no roles beyond "authenticated"); choose an existing account
   instead if your checkout requires a role. Use an account that exists for
   this purpose only: the check deletes only the carts it marked as its own,
   but it does sign in as that account and change its carts.
5. **Live gateways.** The check selects each gateway on its cart to render
   that gateway's form. For gateways in live mode it does so only when you
   tick them under *Live-mode gateways the check may select*, because some
   gateways create a payment at the provider (a payment intent, for example)
   when their form is built; it is never completed. Pages whose live gateways
   are left out are reported as checked only in part.
6. **Payment pages.** By default: the order information, review and payment
   steps of every checkout flow, any step that holds a payment pane, and the
   page where customers add a stored payment method. That page carries the
   policy either way, but the check skips it while no enabled gateway saves
   payment methods, since the form then has nothing to offer. Mark other
   routes too,
   such as a cart page with express checkout buttons, or
   `entity.commerce_payment.add_form` if staff take card payments by
   telephone through an onsite gateway's form in the administration pages.
7. **Interval.** Daily by default. PCI DSS allows up to weekly, or longer only
   with a targeted risk analysis (12.3.1), whose reference the form then
   requires. The check runs from cron: see
   [Day to day](#day-to-day) for making sure a stopped cron is noticed.

Everything is exportable configuration except the probe account and product,
which are content and stored in state. Override per environment in
`settings.php` as usual, for example:

```php
$config['commerce_payment_page_integrity.settings']['monitor']['base_url']
  = 'https://shop.example.test';
```


## Usage

### Rolling out the policy

1. **Inventory.** Run the check (*Overview » Run the check now*, `drush
   payment-page-integrity:check`, or wait for cron) and browse the checkout
   with each payment method you offer. Every script appears on the *Scripts*
   tab.
2. **Review.** Open each script, write why the payment page needs it, and
   authorize it, or reject it. Local files, which come from your own
   codebase, can also be selected on the *Scripts* tab and authorized or
   rejected together, with one justification recorded for each; a file that
   changed after the list was shown is left for you to review again. Inline
   and external scripts are decided one at a time. What you authorize is the
   version you were shown: if the script changed while you were reading, the
   form says so and authorizes nothing. A script nobody has seen the content
   of (an external script the check could not download, for example) is
   authorized as *awaiting confirmation* until the check downloads it and
   you confirm it.
   For a payment SDK the vendor updates in place, choose *Monitor the source
   only*. Pin a versioned external library with
   Subresource Integrity if its server sends CORS headers. Add origins that a
   payment SDK loads at run time with *Add an external script source*.
3. **Review the header baselines** on the *Pages* tab. The first check records
   them as unreviewed, and every check reports an unreviewed baseline as a
   finding until someone accepts it. Accepting records what you looked at: a
   baseline that changed while you were reading is not accepted.
4. **Report-only.** Switch the mode. Browsers now report every script that is
   not authorized. Run it long enough to see every payment method, customer
   type and device; review what is reported on the *Violation reports* tab.
5. **Enforce.** Browsers then refuse unauthorized scripts on payment pages,
   and AJAX responses requested from a payment page stop carrying
   unauthorized libraries, scripts in their markup or `add_js` commands,
   whichever route serves them (the checkout form, a view, a dialog).

### Day to day

- Alerts are listed on the *Alerts* tab. Critical alerts are emailed at once;
  warnings are rate-limited and follow in the cron digest, most severe first;
  notices are not emailed unless you lower the email threshold under
  *Alerts*. Open each one, investigate, and record what you
  found and did; acknowledging or resolving records your name and the time.
  The module never resolves an alert itself: when the condition goes away
  (the policy is back, the script is authorized) the alert is marked
  *condition cleared* and stays open until a person resolves it, so an
  attack that comes and goes leaves a record someone has to look at.
- **Deployments.** Browsers refuse an authorized local file whose content no
  longer matches the hash that was authorized, so a deployment that changes
  payment page JavaScript must re-authorize it. Add this step to the
  deployment, before customers reach checkout:

  ```
  drush payment-page-integrity:reauthorize \
    --justification="Release 2.4.1: payment module update"
  ```

  It re-authorizes only authorized local files whose content changed, records
  the justification, and lists what it did (`--dry-run` lists without
  changing anything). The server cannot tell a deployment from tampering;
  this command is how the deployment says "these changes are ours". A
  changed file nobody re-authorized stays blocked and raises an alert. The
  setting *When an authorized local script changes on disk* can let changed
  files run
  until re-authorized (PCI DSS allows authorization "as soon as possible
  after a change"), but then a tampered file runs too, and the setting
  raises a critical alert when chosen.
- **Settings changes** are recorded in the history with each value before
  and after, whoever or whatever made them (the form, a configuration
  import, Drush). A change that weakens the protection (excluding a page,
  switching monitoring off, a less strict mode or policy, longer intervals,
  shorter retention, fewer recipients) raises a critical alert.
- **A stopped cron.** The check runs from cron. If no check has succeeded for
  a day longer than the interval, the next cron run raises a critical alert.
  A cron that never runs again cannot raise anything from inside the site,
  so for the 11.6.1 frequency to be guaranteed, either run the check from a
  scheduler you already monitor (`drush payment-page-integrity:check
  --fail-on=failure` exits non-zero when it fails) or have a monitor watch
  `last_successful_check` in `drush payment-page-integrity:status
  --format=json`.
- The status report shows the policy mode, the last check, unreviewed and
  changed scripts, and unresolved alerts.

### Evidence

The *Export* tab downloads, as CSV or JSON:

| Dataset | Contents |
|---|---|
| inventory | every script with source, hashes, pages, status, justification, who decided and when, integrity method |
| history | every discovery, change, decision, baseline change, settings change, alert response, export and check run, with user (as recorded at the time) and time, and the row's chain value |
| alerts | alerts with severity, occurrences, the recorded response, and when the condition cleared |
| violations | browser violation reports, aggregated and redacted |
| pages | monitored pages, header baselines (who accepted them, when) and last check |
| all (JSON) | all of the above with the settings in force and the result of verifying the history chain |

Each download is recorded in the history, so download links carry a
token and another site cannot make a reader's browser download.
`drush payment-page-integrity:export all > evidence.json` does the same from
the command line. CSV cells that a spreadsheet would treat as formulas are
neutralized, including after a separator.

**The history is tamper-evident.** Each row carries an HMAC of its content
and of the previous row's value, keyed with the site's hash salt, so a row
changed, removed or inserted in the database breaks the chain from there on.
Cron verifies the chain daily and raises a critical alert when it is broken,
and the export includes the verification. Every decision, alert response and
settings change also writes the chain value to the log channel, so a copy
forwarded to a log server can show what the head of the chain was at the
time: removing the newest rows leaves an intact but shorter chain, and only
that copy shows it. Someone who has both the database and the hash salt can
rewrite the chain; the forwarded log is what such a person cannot reach.


## What this covers for your assessor, and what it does not

PCI DSS compliance is a determination your assessor or acquirer makes about
your whole environment. This module is a control that helps meet two
requirements; it does not make a site compliant, and no module can.

### What the module provides

| Requirement element | How |
|---|---|
| 6.4.3 "a method … to confirm that each script is authorized" | Per-script authorization by a permissioned user, enforced in the browser: only authorized script elements receive the response nonce; authorized inline scripts are allowed by hash. |
| 6.4.3 "a method … to assure the integrity of each script" | Content hashes of every script (SHA-384), compared on every check; Subresource Integrity on local scripts and on pinned external scripts; inline scripts are pinned by their CSP hash; served copies compared with the files on disk. |
| 6.4.3 "an inventory of all scripts … with written business or technical justification" | The inventory, with mandatory justification, exportable. |
| 11.6.1 alert on unauthorized changes to scripts "as received by the consumer browser" | The scheduled check requests each payment page as a signed-in customer, with each gateway selected in turn, downloads the scripts the page references with a browser's headers and the page as referrer, and hashes what it receives; browser violation reports; live page views and AJAX responses. Alerts by email and log. |
| 11.6.1 alert on changes to "security-impacting HTTP headers" | The check compares the configured headers (CSP, HSTS, X-Frame-Options, X-Content-Type-Options, Referrer-Policy, Permissions-Policy, COOP/COEP/CORP, Access-Control-Allow-Origin, Set-Cookie attributes and more) with an accepted baseline, and raises a critical alert when the payment page policy is missing. |
| 11.6.1 "at least weekly" or per targeted risk analysis | Configurable interval, daily by default; longer than weekly requires a risk analysis reference; a failed check is a critical alert, and so is an overdue one at the next cron run (a cron that never runs needs outside monitoring, see [Day to day](#day-to-day)). |
| 11.6.1 customized approach objective: anti-skimming measures "cannot be removed from payment pages without a prompt alert" | A missing or altered payment page policy and any settings change that weakens the protection raise critical alerts, emailed at once. A changed authorized script raises a warning, emailed in the digest; a removed one raises a notice on the Alerts tab. Alerts are never resolved by the system. |
| The assessor's testing of 11.6.1 (settings, monitored pages, results, frequency) | The Pages tab, the settings, the history, and the export. Which testing procedure each one answers is for your assessor to say. |
| 12.10.5 responding to alerts from the change- and tamper-detection mechanism | Responses recorded per alert with user, time and note. |

### What remains your responsibility

- **Policies, procedures and roles.** 6.1.1, 6.1.2, 6.4.3.a, 11.1.2 and 12.10.5
  require documented processes and assigned people. The module records what
  people do; it does not write your policies or train anyone.
- **The quality of authorizations.** The module makes sure every script has a
  justification and a decision; whether the decision is right is a human
  judgment. Review what a script does before authorizing it.
- **Scripts inside your payment provider's iframe or hosted page.** They are
  the provider's responsibility, not this module's. Ask your provider for
  their attestation (AOC). The scripts on your own page, including the ones
  that load the provider's iframe, are yours.
- **Redirects.** The scripts on your page that holds the redirection
  mechanism are still yours. Whether 6.4.3 and 11.6.1 apply to your
  assessment is not yours or this module's to decide, and the PCI Security
  Standards Council's FAQ 1331 on the subject has been revised since this
  was written: ask your assessor or your acquirer, and read the current FAQ.
- **Which SAQ applies.** SAQ A has no 6.4.3 or 11.6.1. Its eligibility
  criterion asks a merchant whose page embeds the provider's payment form
  (an iframe) to confirm "their site is not susceptible to attacks from
  scripts that could affect the merchant's e-commerce system(s)"; FAQ 1588
  says that can be confirmed with techniques such as those in 6.4.3 and
  11.6.1, and that the criterion does not apply to redirects. This module is
  one way to support it; your acquirer decides which SAQ you use.
- **What the check cannot see.** It requests pages as one customer (the probe
  account) with one cart per checkout flow, once per payment gateway that
  cart can use (live-mode gateways only if you allow it). Content shown only
  to some customers, payment methods that only appear for some orders, A/B
  tests or geographic variation are covered by live page observation and
  browser reports, not by the check. The step that processes payment is
  never requested, because rendering it attempts a payment; browser reports
  cover it. Routes whose parameters the check cannot fill (other than the
  user and the cart) are also covered by observation and reports only.
- **What anything that sees the check can do.** The check's requests look
  like a browser's (a browser User-Agent and headers, the payment page as
  referrer for scripts, the sign-in credential in a cookie whose name is
  derived per site), but they come from the server's own address, without a
  real browser's other cookies, and on a schedule. A skimmer that serves a
  clean page to data-centre addresses, or a compromised edge worker that
  knows what to look for, can still tell. Browser reports and live page
  views are what cover that; a commercial monitoring service that requests
  pages from residential addresses with real browsers sees more.
- **What CSP cannot see.** With `'strict-dynamic'` (needed by Drupal AJAX and
  most payment SDKs) scripts that an authorized script loads at run time are
  trusted; the companion report-only policy reports those from origins that
  are not in the inventory, but a compromised authorized script that loads
  from an authorized origin, or changes its own behavior, is only caught by
  the content hash comparison (and only for scripts monitored by hash). Inline
  event handlers are blocked rather than inventoried.
- **Single-page checkouts.** If your checkout keeps scripts loaded across
  steps (a decoupled or single-page front end), every view is a payment page;
  this module protects Drupal-rendered pages.
- **The server itself.** Someone who can change the code or the database of
  the site can change the inventory too. Server security (6.x, 8.x, 10.x)
  still matters; the history makes such changes visible, the check from
  outside makes edge or CDN tampering visible.
- **Retention and logs.** Alerts and routine history are kept for the
  configured period (400 days by default, at least 365, to match the 12
  months of 10.5.1); decisions are kept while the module is installed. The
  module cannot be uninstalled unless the evidence was exported in the last
  seven days, because uninstalling deletes it. Forward the module's log
  channel to your SIEM if your logging requirements (10.x) call for it; it
  carries the history's chain values.

The module is built not to store cardholder data, and removes what it can
recognize: violation report URLs lose their query string; the URL of an
external script that is not in the inventory is stored as its origin only; digit
runs of card-number length (with spaces, dots, dashes, slashes, plus signs
or underscores between them), their base64 and hex encodings, and email
addresses are removed from everything stored; cookie values are never
recorded; client IP addresses are only used, hashed, for rate limiting. A
card number encoded some other way in a report would not be recognized,
which is why unknown URLs keep only their origin.


## Architecture

The code is in two layers, so the engine can protect pages that have nothing
to do with Commerce (a patient intake form, a page under a data sovereignty
policy). The separation is at the class level; a separate package would
still mean a module of its own, with its own namespace, service tag and
settings, which this module would then depend on:

- **The engine** (`Inventory`, `Policy`, `Report`, `Monitor`, `Alert`,
  `History`, `Export`, `Page`): inventory, authorization, policy, change
  detection, alerts and evidence. It refers to no Commerce class, service or
  entity; a unit test enforces that.
- **The Commerce integration** (`src/Commerce`): which checkout steps are
  payment pages, the probe cart, and when Commerce's form for adding a
  payment method is worth checking. It implements
  `SensitivePageProviderInterface`.

### Which pages are sensitive

`SensitivePageResolver` asks the services tagged
`commerce_payment_page_integrity.sensitive_page_provider`:

- `CheckoutPageProvider` (Commerce): for every enabled checkout flow, the
  steps listed in the settings and, with detection on, every step holding a
  pane that extends `PaymentCheckoutPaneBase` or whose ID is listed (Commerce
  puts payment panes on whichever step the flow configures). The step holding
  `payment_process` is a payment page but is never requested by the check.
  It analyzes a fresh plugin instance: the instance a flow entity holds is
  shared with the checkout form, and building its panes before the order is
  set on it would leave them without an order.
- `RoutePageProvider`: routes listed in the settings. The service is its
  Commerce subclass, `CommerceRoutePageProvider`, which skips the form for
  adding a payment method while no enabled gateway saves payment methods.

Pages are identified by IDs such as `checkout.default.review`. The decision
is cached per flow and invalidated by the flow's and the settings' cache
tags, and on module changes.

### What happens on a payment page view

1. **Routing (REQUEST, priority 30).** The page cache kill switch is
   triggered. A response carrying a per-response nonce must never be served
   twice, and the anonymous internal page cache ignores max-age, so it is
   switched off for these routes outright. (Checkout for anonymous customers
   already has a session, so this changes nothing for them in practice; it
   makes the guarantee unconditional.) The kill switch is a dynamic page
   cache policy too, so payment pages are not stored there either.
   `PageCacheTest` checks both, and that the nonce in the HTML is the one in
   the header.
2. **Asset resolution.** `PaymentPageAssetResolver` (decorating
   `asset.resolver`) turns JavaScript aggregation off on payment pages, so
   each script is its own element: one inventory item, one decision, one
   integrity value. CSS is untouched. The resolver caches by library set and
   the optimize flag, so other pages keep their aggregates.
3. **Rendering.** `PaymentPageJsCollectionRenderer` (decorating
   `asset.js.collection_renderer`) renders asset by asset and gives each
   authorized script the response nonce and, for local files, an integrity
   attribute with the SHA-384 that was authorized (not the file's current
   one, so a modified file is refused by the browser).
   `PaymentPageAttachmentsProcessor` does the same for `<script src>`
   elements modules add through `html_head`. Decisions read a cached
   authorization map: no queries per page view.
4. **Placeholders.** On payment pages, `PaymentPagePlaceholderStrategy`
   (priority 50, ahead of BigPipe) renders every placeholder in the main
   response, so nothing is streamed afterwards with its own scripts:
   everything goes through the renderer above and the inventory.
   `BigPipeTest` checks a block that BigPipe would otherwise stream. Other
   pages keep BigPipe.
5. **Response (RESPONSE, priority -10).** The policy is added (see below). On
   AJAX responses in enforce mode, libraries containing an unauthorized
   script are removed from the attachments before core turns them into
   `add_js` commands, because under `'strict-dynamic'` the browser would trust
   scripts that Drupal's trusted AJAX code inserts. The page an AJAX request
   comes from is found from its `Referer`, so this applies to any route a
   payment page calls (a view, a dialog), not only to the checkout form;
   `AjaxWithholdingTest` checks both. The same goes for `add_js` commands a
   callback adds itself, and for script elements written into the markup of
   a command; markup holding a script tag the parser cannot place (see
   below) is not sent at all. A site that sends `Referrer-Policy:
   no-referrer` hides the referring page, and then only AJAX served by the
   payment page's own route is checked.
6. **After the response (TERMINATE).** The page as sent is parsed with an
   HTML5 parser (the one core uses) and inventoried, at most once per page per
   configured interval, so customers never wait for it and busy checkouts do
   not write on every view. Scripts are attributed to the library asset they
   were rendered from. AJAX responses are inventoried the same way, inline
   scripts in their markup included.

The HTML5 parser (the one core uses) does not build every page exactly as a
browser does: it reads `noscript` as markup where a browser with scripting
reads raw text, keeps SVG's `style` raw, and ends some comments, raw text and
scripts in other places, each of which can hide a script from it. So the
markup is also read with the HTML tokenizer's own rules for where comments,
raw text (`style`, `textarea`, `title`, `noscript`, …) and script content
end, and every script tag found that way must match a script element the
parser built, with the same type, sources and content. One that matches
none is a script the inventory cannot read: the check reports it as a
finding, page views and AJAX responses raise a *Script tag the inventory
cannot read* alert, and under enforce AJAX markup holding one is withheld.
Commented-out scripts, old conditional comments and script tags shown as
text (in a `textarea`, an attribute) are skipped, as a browser skips them.
After an `svg`, `math` or `select` element, which can change whether an
element's content is raw text, such content is read as possible markup,
which can only find more. A script in SVG is inventoried by both its `src`
and its `href`, since a browser may already have left the SVG.

### The policy

```
Content-Security-Policy[-Report-Only]:
  script-src 'nonce-R4nd0m…' 'strict-dynamic' 'sha384-<inline>' …
             https://shop.example.test/core/misc/
             https://js.provider.example/v3/sdk.js 'report-sample';
  object-src 'none'; base-uri 'self';
  report-uri https://shop.example.test/payment-page-integrity/report/<page>/<sig>;
  report-to commerce-payment-page-integrity
```

- The nonce (128 bits, per response) is the authorization: only authorized
  script elements carry it. With the csp module installed, its nonce is used,
  so scripts it nonces and scripts this module nonces share one source.
- Inline scripts are authorized by their SHA-384 hash, which also pins their
  content. An inline script that embeds per-customer data has a new hash on
  every view and can never be authorized; the module stops recording those
  after a limit and says so.
- `'strict-dynamic'` (on by default) lets authorized scripts load others.
  For browsers without it, and when it is turned off, the policy lists
  sources instead of `'self'`: the directory of each authorized file in the
  code (`core/misc/`, a module's `js/`), each authorized file in the public
  files directory by its exact URL (that is where uploads land), and each
  authorized external script by its URL, or by its directory for a source
  added as a prefix ending in `/`. Turning `'strict-dynamic'` off therefore
  lets any file in those code directories run without its nonce, and raises
  a critical alert.
- A **companion report-only policy** with the same source list and no
  `'strict-dynamic'` reports scripts that authorized scripts load at run
  time from anywhere not in the inventory, including other local files, so
  run-time loads are not invisible. A run-time load from a directory or URL
  prefix the inventory lists is not reported.
- `report-to` is only sent over HTTPS, where browsers accept
  `Reporting-Endpoints`; browsers that see `report-to` drop `report-uri`.
  Reporting can be sampled on busy stores; enforcement never is.
- Additional directives (`frame-src`, `connect-src`, `form-action`, …) can be
  configured; they are validated again when the policy is built, whatever
  wrote them. They cannot touch the script directives; the settings that do
  (strict-dynamic, `'unsafe-eval'`, the mode) raise a critical alert when
  loosened.

**With the csp module**, the payment page policy is applied in its
`csp.policy_alter` event, last (priority -1024): `script-src` and
`script-src-elem` of the policy with the same disposition are replaced,
`script-src-attr` is removed so it falls back, `object-src` and `base-uri` are
set only where the site left them unset, extra directives are appended, the
report URI is added and `report-to` points at this module. Everything else
the site configured stays. If the csp module's policy of that disposition is
disabled, it sends no header and this module sends its own. Either way there
is one policy per disposition, plus the companion.

### Change and tamper detection

`IntegrityCheck` runs from cron at the configured interval, from Drush, or
from the admin UI as a batch:

1. It ensures the probe account, asks each page provider to prepare (the
   Commerce provider creates one draft cart per checkout flow for the probe
   account with the entity API, from a product that resolves to that flow,
   so add-to-cart events do not fire; it marks each cart as the check's own
   and places it on the last step the check requests), and lists the pages
   it can request.
2. It asks the provider how to request each page. The Commerce provider
   answers once per payment gateway the cart can use, selecting that gateway
   on the cart before the request, because many gateways render their form
   or SDK only when selected. Live-mode gateways are left out unless the
   settings allow them, and the page is then requested once without a
   gateway selected.
3. For each request it sends `GET` to the storefront base URL with a browser
   User-Agent and headers and a cookie whose name is derived from the site's
   hash salt, holding a token signed with the site's private key, bound to
   that one path, valid for five minutes, usable once.
   `ProbeAuthenticationProvider` signs the request in as the probe account,
   and its route filter refuses the credential on any page that is not a
   sensitive page the check may request. A page cache request policy keeps
   these requests out of the page cache. No redirects are followed.
4. It normalizes the monitored headers (nonces masked, cookies reduced to name
   and attributes) and compares them with the page's baseline; the first
   check records an unreviewed baseline, reported as a finding until
   accepted. It checks that the page's own policy arrived, and that its
   script directives are the ones the inventory builds (so authorizing a
   script is not reported as a header change, and an edge that rewrites the
   policy is).
5. It asks the provider whether the whole page arrived. The Commerce
   provider checks that every payment pane visible for that cart and gateway
   is in the HTML; if one is not, the page is reported as *checked only in
   part* with the reason, never as passing.
6. It extracts every script, downloads each local file through the same
   storefront URL (comparing what was served with the file on disk) and each
   external script through the SSRF guard, both with the page as referrer,
   and records everything in the inventory, which alerts on new, changed and
   rejected scripts. Scripts that disappeared since the last check are
   recorded too. An external script authorized before anyone saw its content
   is not bound to the first download; it is marked as awaiting
   confirmation, and an alert asks someone to confirm it.
7. It deletes the carts it marked and records the run. A run that cannot
   check any page raises a critical alert and is retried after an hour.

**Side effects of the check** that a site may notice:

- Creating the probe account runs every `hook_user_insert`, so modules that
  sync accounts to a CRM, newsletter or marketing tool create a contact for
  `payment_page_probe`. Choose an existing account that those modules
  ignore if that matters.
- Each cart uses an order ID, so with order numbers drawn from IDs there are
  gaps.
- Commerce refreshes the cart on each request, which runs tax, shipping,
  promotion and price integrations (a tax service quote, for example) once
  per request.
- Building a gateway's form can contact the provider; see the live-mode
  gateway setting.

**External fetches are SSRF-guarded**: URLs come from page markup, which an
attacker who can inject a script tag controls. Only `https` on port 443, no
credentials in the URL, every resolved address must be globally routable
(private, loopback, link-local, CGNAT, documentation, multicast, reserved, and
IPv4-mapped, NAT64 and 6to4 forms of those are refused), the connection is
pinned to the vetted address (`CURLOPT_RESOLVE`, defeating DNS rebinding),
redirects are re-vetted (at most three), timeouts are 5 s to connect and
20 s in total, and bodies are capped (3 MB per script, 5 MB per page). The
storefront base URL is the one exception: an administrator configured it and
it is often an internal address. Two limits remain: name resolution has no
timeout of its own (the system resolver's applies), and a site-wide proxy in
`http_client_config` would route the fetch through the proxy, which then
resolves the name itself and the pinning no longer holds.

### The violation report endpoint

`POST /payment-page-integrity/report/{page}/{signature}` is open to anyone,
because browsers send reports without credentials. Every step is cheap before
the next: the HMAC signature of the page ID (404 when wrong), the declared
size (413) and media type (415) before the body is read, per-client and
global rate limits (429, client addresses only as a keyed hash in the flood
table, IPv6 addresses by their /64), a capped read, a JSON depth limit and at
most 50 reports per body. Reports about another host are dropped. Values are
bounded and redacted, unknown external URLs are reduced to their origin, and
identical reports (page, directive, disposition, blocked resource, source
file) share one row with a counter.

Reports are unauthenticated, so the endpoint is built for made-up ones:

- **New kinds are rationed, counting goes on.** Each sender may add 20 new
  kinds an hour and the site 400; beyond that, reports are only counted on
  one row per page and a single *violation flood* alert says so. A report of
  a kind already stored is always counted.
- **A reserve for newcomers.** When the site's allowance is used up, a
  sender's first new kind of the hour still gets in, from a reserve of 200,
  so a few senders cannot crowd out the browsers of real customers.
- **The table never fills.** At 10,000 kinds the least recently seen are
  dropped to make room.
- **Alerts are grouped and ordered.** New kinds alert (a warning for an
  unknown script, a notice for one already awaiting review, nothing for
  browser extension noise), one alert per page, directive, disposition and
  origin, so a flood of made-up URLs on one origin is one alert. A kind
  seen before counts on its open alert, or raises a new one once that alert
  was resolved, so a script that comes back is never silent. Critical
  alerts are emailed at once, whatever the hourly email limit; the digest
  sends the most severe first and says how many are still waiting.

Someone with thousands of addresses can still use up the reserve; the flood
alert is what tells you. Responses have no body and no cookie.

### Storage

Six tables, all removed on uninstall: `cppi_script` (inventory),
`cppi_script_page` (sightings), `cppi_event` (append-only, chained history),
`cppi_alert`, `cppi_violation`, `cppi_page` (baselines and last check).
Because that deletes the evidence, uninstalling is refused until the
evidence has been exported in the last seven days (with the Export tab or
`drush payment-page-integrity:export`), unless the history is empty.
Uninstalling also deletes the probe account the module created (an account
you chose is kept) and its marked carts, the state keys, the spent probe
tokens and the site-wide flood entries; per-client flood entries expire on
their own within the hour. Retention: violation reports 90 days, resolved
alerts and routine history 400 days by default (at least 365); authorization
decisions, settings changes and alert responses are kept.

Alert summaries, history messages and check results are stored twice: as the
English text recorded at the time, which is the evidence (exports, logs, the
`AlertRaisedEvent`), and as the untranslated template with its arguments, so
that screens and emails can show them in any language, as core's database
log does. `StoredMessage` does both; pass `TranslatableMarkup` to
`AlertManager::raise()` and `EventLog::log()` and it happens on its own.


## API

### Sensitive page providers

Implement `\Drupal\commerce_payment_page_integrity\Page\SensitivePageProviderInterface`
and tag the service `commerce_payment_page_integrity.sensitive_page_provider`
(higher `priority` is asked first) to protect pages of your own:

```yaml
services:
  mymodule.intake_page_provider:
    class: Drupal\mymodule\IntakePageProvider
    tags:
      - name: commerce_payment_page_integrity.sensitive_page_provider
        priority: 10
```

| Method | Purpose |
|---|---|
| `id()` | Provider ID, for example `patient_portal`. |
| `pages()` | Every page, as `SensitivePage` objects keyed by ID. |
| `fromRouteMatch($route_match)` | The page a routed request is for. Runs on every request: keep it cheap, never change state. |
| `cacheTags()` | Cache tags of the two methods above. |
| `probeParameters()` | Route parameters this provider can supply to the check (the engine supplies `user`). |
| `prepareProbe($account, $pages)` / `finishProbe()` / `cleanupProbe()` | Create and remove what the check needs (a cart, a draft record), and return its route parameters. |
| `probePlan($page, $prepared)` | How to request a page: one or more variants (the Commerce provider makes one per payment gateway), each with its route parameters, or a reason it was left out. |
| `prepareVariant($page, $variant, $prepared)` | Set up one variant just before its request (select the gateway). |
| `verifyProbe($page, $variant, $html, $prepared)` | Whether the whole page arrived; a reason makes the result *checked only in part*. |
| `requirements()` | Status report entries about the provider's configuration. |

`SensitivePage` holds the page ID (`[a-z0-9_.]{1,128}`), a label, the route
name, the route parameters that identify the page, the parameters the check
must supply, and whether the check may request it. Implement
`ConfigurableSensitivePageProviderInterface` to add a section to the settings
form. The interfaces and value object are the stable API; the engine services
below are too.

### Events

- `commerce_payment_page_integrity.alert_raised`
  (`\Drupal\commerce_payment_page_integrity\Event\AlertRaisedEvent`): once per
  new alert, after it is stored, logged and emailed. Forward alerts to a SIEM,
  chat or paging service. Summaries can quote browser reports: escape them.

### Services

All are autowirable by class name.

| Service | Use |
|---|---|
| `Page\SensitivePageResolver` | Which pages are sensitive; the current request's page. |
| `Inventory\ScriptInventory` | Record observations, authorize, reject, revoke, add external sources, list. |
| `Monitor\IntegrityCheck` | Run the check (`run()`), or step by step (`start()`, `checkPage()`, `finish()`). |
| `Alert\AlertManager` | Raise, list and respond to alerts. |
| `Export\EvidenceExporter` | Stream the evidence datasets. |

### Drush

| Command | Alias | Does |
|---|---|---|
| `payment-page-integrity:check [--fail-on=findings\|failure\|never]` | `ppi-check` | Runs the check; exits non-zero on findings by default, for a post-deploy step. |
| `payment-page-integrity:status [--format=table\|json]` | `ppi-status` | Mode, inventory counts, unresolved alerts, last check. |
| `payment-page-integrity:export [dataset] [--format=json\|csv]` | `ppi-export` | Writes evidence to standard output. |
| `payment-page-integrity:reauthorize --justification=… [--dry-run]` | `ppi-reauthorize` | Re-authorizes authorized local files whose content changed, as a deployment step. |

For example, after a deployment:

```
drush payment-page-integrity:reauthorize --justification="Release 2.4.1"
drush --uri=https://shop.example.test \
  payment-page-integrity:check --fail-on=failure
```

### Logging

Everything is logged to the `commerce_payment_page_integrity` channel, with
alert severities mapped to log levels. Decisions, alert responses and
settings changes are logged with their history row ID and the first 16
characters of its chain value; as with any log entry, Drupal records the
acting user. Logs carry no card data and no client addresses.


## Performance

Measured in a ddev container (PHP 8.4, MariaDB 11.8, Apple silicon) with
5,000 scripts and 50,000 history rows in the tables. The budgets are the
targets the design was held to; what the tests enforce is the number of
queries and the memory (`ScaleTest`), because timings describe a machine, not
the code. `CPPI_BENCH=/path/to/file.json` makes the test write the timings
again on your own hardware. The scheduled check requests each payment step
once per payment gateway the cart can use, so its time grows with the number
of gateways; the figure below is for a store with one.

| On | Cost | Budget |
|---|---|---|
| A payment page view: decision per script | 1.6 µs, no queries | 10 µs |
| A payment page view: building the policy headers | 0.6 ms, no queries | 2 ms |
| After the response: parsing a 200 KB page with 60 scripts | 24 ms, at most once per page per 300 s | 100 ms |
| After the response: recording 60 known scripts | 20 ms | 100 ms |
| One violation report, end to end | 1.4 ms | 5 ms |
| The scripts screen (5,000 scripts) | 3.4 ms of queries, constant count | 50 ms |
| Exporting 50,000 history rows as CSV | 0.26 s, 3 MB, memory flat | 5 s |
| A clean scheduled check (3 pages, 17 scripts, loopback) | 0.6 s | 30 s |

- **Other pages:** one route check per request; an AJAX response with a
  same-site referrer also gets one route match for the referring page.
- **Payment pages:** placeholders are rendered in the main response rather
  than streamed by BigPipe, so the page arrives whole rather than in parts;
  checkout pages are rarely heavy enough for that to show.
- **Report endpoint:** the per-client and site-wide rate limits cap the load
  an attacker can cause.
- **Admin screens:** a constant number of queries per screen, paged at 50
  rows.

Serving payment page JavaScript unaggregated means more, smaller requests on
those pages only; over HTTP/2 the effect is small, and it is what makes
per-script authorization and integrity possible.


## Troubleshooting

- **Checkout breaks after switching to enforce.** Switch back to report-only
  and look at the *Violation reports* tab: a script that was not authorized,
  an origin a payment SDK loads from (add it as an external source), an inline
  event handler (move it into a script file), or `eval` (only if a payment
  script truly needs it, allow `'unsafe-eval'`).
- **"Served copy … differs from the file on disk".** A CDN, proxy or edge
  worker rewrites JavaScript (minification, injection). Turn that off for
  scripts, or turn off local Subresource Integrity, since browsers would
  refuse the rewritten files.
- **The check fails with "base URL is not configured".** Set the storefront
  base URL, or run Drush with `--uri`. Cron that runs in visitors' requests
  needs the base URL too unless `trusted_host_patterns` is set.
- **The check gets HTTP 403 or a redirect.** The probe account cannot open
  the page: give it the role your customers have (for the form that adds a
  payment method, a role with *Manage own payment methods*), choose a product
  it can buy, or check that the step is reachable for a cart. If no customer
  can open the page, remove it from the settings.
- **"More than N unreviewed inline scripts".** An inline script embeds data
  that changes per customer. Pass the data through `drupalSettings` instead.
- **Reports never arrive.** Reporting is sampled (check the percentage),
  rate-limited, or the site is on plain HTTP behind a proxy that changes the
  host: reports about another host are ignored.
- **Reports thin out under normal traffic behind a CDN.** Without Drupal's
  `reverse_proxy` and `reverse_proxy_addresses` settings every browser
  appears to come from the edge's few addresses, and they share one
  sender's limits. Configure the reverse proxy settings.
- **A page shows "Checked only in part".** The reason is on the *Pages* tab:
  usually a live-mode gateway the check may not select (see the setting), a
  payment pane that did not render for the probe cart, or a cart that could
  not be made (no purchasable product in a published store).
- **A changed file is refused after a deployment.** Run
  `drush payment-page-integrity:reauthorize` as a deployment step (see
  [Day to day](#day-to-day)).
- **Stripe: companion reports for `*.js.stripe.com`.** Stripe.js loads
  further scripts from its subdomains; `'strict-dynamic'` allows them, and
  the companion policy reports them until you add the source with *Add an
  external script source*.
- **PayPal buttons unstyled with a `style-src` directive.** The PayPal SDK
  takes a nonce through `data-csp-nonce`, which this module cannot add to a
  script that commerce_paypal loads from JavaScript. It only matters if you
  restrict `style-src` through additional directives; leave `style-src` out
  in that case.
- **"Script tag the inventory cannot read".** A browser builds a script on
  the page that the inventory did not see as it will run: one after a
  `noscript`, inside SVG or after an odd comment (how skimmers hide from
  tools), or one whose content a browser reads further than the parser (a
  `</script >` end tag, `<!--<script>` inside a script). Commented-out
  scripts and conditional comments do not raise it. After an inline `svg`
  or a `select`, a script tag written inside a `style`, `textarea` or
  `title` may still raise it; move such text out. Find the script in the
  page source.
- **A script is missing from the inventory.** It may be added only for some
  customers, or by a script at run time; browse those journeys, or add the
  origin by hand.


## FAQ

**Does installing this make my site PCI DSS compliant?**
No. It provides the controls and evidence for 6.4.3 and 11.6.1. Compliance
depends on your whole environment, your documented processes and your
assessor. See [What this covers](#what-this-covers-for-your-assessor-and-what-it-does-not).

**My payment provider uses an iframe. Do I still need this?**
Yes, for the page that embeds the iframe: the scripts on your page can still
read or overlay the payment form. The scripts inside the iframe are the
provider's responsibility.

**Why does the policy use a nonce and not a list of URLs?**
A URL list allows anything from an allowed host, including a skimmer uploaded
to it. The nonce is only given to the script elements Drupal renders for
authorized inventory items.

**Why not Subresource Integrity on every external script?**
Many vendors, payment SDKs among them, update their scripts in place and
forbid pinning; pinning them would break checkout on their next release. Pin
versioned libraries; monitor SDKs by source.

**Can I use this with the csp module?**
Yes; the payment page policy is merged into the csp module's policy.

**Does it slow down checkout?**
No measurable server time on page views (see Performance); the page is
inventoried after the response is sent.

**Can it protect pages that are not Commerce pages?**
Yes: implement a sensitive page provider (see API), or mark the route in the
settings.


## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
