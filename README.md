# TES Mailer

[![Checks](https://github.com/Bryant-Cook/TES-Mailer/actions/workflows/checks.yml/badge.svg)](https://github.com/Bryant-Cook/TES-Mailer/actions/workflows/checks.yml)

TES Mailer is a WordPress plugin for theepicstorm.com. It replaces Mailchimp. It stores subscribers, builds the monthly newsletter from YouTube, and sends every store email in one design. It sends from the web server itself, so no paid email service is involved.

## What it does

- Monthly newsletter. On the 27th, it ranks the last month of long-form videos by views and builds a draft with the top 3. Each video gets a title and a blurb from the video description's DECK DESCRIPTION section. If a guide matches the deck, the video also gets a Sideboard Guide button. The draft also gets best-selling guides, a 5-star review quote, and the featured token pack. You get a Mac push. You approve it, and it sends on the 1st at 10am. When the send starts, it gets fresh view counts from YouTube and puts the 3 videos in order by the new counts. If the preheader is the generated "#1 in <month>" line, it changes to the new #1 video. The email is a recap, so the headline, subheading, and preheader name the month the videos are from (November on the December 1 email). The eyebrow names the send month.
- Weekly video recap (opt-in). Every Friday at 1pm, it finds the long-form videos from the past week (Monday, Wednesday, and Friday) and builds a recap draft. Each video gets its day and a Watch button. When the deck has a sideboard guide, the video also gets a Sideboard Guide button and the guide's star rating (if it has reviews). The draft also gets a review quote (a review of one of that week's guides first, then every 5-star review in turn) and the featured token pack. It sends Saturday at 10am, only to subscribers who checked "Weekly video recap" on the preferences page. When the send starts, it gets fresh view counts from YouTube. A video under 1,000 views ("Hide view counts under" on the recap's page) shows no count. Subject lines and preheaders rotate every week. Campaigns > Recurring emails > Weekly Video Recap turns on auto-send.
- Coming Up on the Channel. On the 8th and the 22nd, an email lists the decks on the Recording Queue and the two newest "Just recorded" videos. It builds a few days early. The deck list renders live from the queue, so the email that sends has the decks added or removed after the build. At the proof copy and again at the send, it asks YouTube for the "Just recorded" videos. It hides any video that was deleted or made private. When the send starts, a Mac push lists the decks added, removed, or changed since the proof copy (or since the build). If the queue is empty, the send stops and the campaign goes back to review.
- Public preferences page at /email-preferences/ (shortcode `[tes_email_signup]`). New addresses sign up with the emails they check. An address already on the list gets its private preferences link by email, at most once every 15 minutes.
- Year in Storm (Annual wrap-up). On December 20, it ranks the last 365 days of long-form videos by views and builds a draft with the top 5 videos of the year, top sideboard guides of the year, a 5-star review quote, and the featured token pack, scheduled for December 28 at 10am. When the send starts, it gets fresh view counts from YouTube and puts the 5 videos in order by the new counts. If the preheader is the generated "#1 video of <year>" line, it changes to the new #1 video.
- Review quotes. Every email takes its quote from one shared rotation. A pick skips any quote on a campaign that sent in the last 60 days or is due in the next 60 days, including a quote you picked by hand. Then it takes the quote used longest ago. One-to-one emails (welcome, cart, coupon reminder, guide update) also skip the campaign quotes, but they do not use up the rotation. The rotation's memory is the `tes_mailer_quote_log` option.
- Approval alerts. If a campaign waits for approval, the Mac shows a red card every morning for the last 3 days, one hour before the send time, and as soon as the time passes without an approval.
- Waiting alerts (`class-waiting.php`, 8 AM). The Mac shows a red card for held shipping orders (every morning), donation decks with no details (after 3 days, then weekly), product reviews that wait for approval (after 2 days, then weekly), and a month with no Matchup Mulligan (3 days before the date and on that morning).
- Review rewards. An honest review (any star rating) earns one code by email: 20% off merch or one sideboard guide, whichever saves the buyer more. A second review from the same order raises the same code by 5% (25%). One code per order, locked to the order's email address. The review shows "Received a discount for this review", and emails never quote it. Settings: Campaigns > Review Thank-You Code.
- Review Catch-Up (campaign type `review_catchup`). A one-time review request for recent buyers with something left to review. Its recipients come from orders, never from the subscriber list.
- Still Want These? (campaign type `winback`). It asks customers with no opens or clicks to click once to stay on the list. Two weeks after it sends, everyone who did not click becomes inactive and gets no more campaigns.
- Still Want These? (automatic). The 180-day rule sends it before it stops campaigns, to at most 50 people each morning and once a year per person. Without a click in 14 days, the person becomes inactive.
- Stars in test and preview emails open a practice page. It saves nothing, and submitting it sends a sample code to the test address.
- Proof copies. Every campaign with a send time (newsletter, weekly recap, Coming Up, Sleeve Report, sale, Year in Storm) sends one "[PROOF]" copy to the test address 24 hours before it goes out. The subject says the send time and whether the campaign still needs your approval. A campaign built later than that, like the weekly recap, sends its proof on the next 5-minute tick. A new send time sends a new proof. Settings > Sending > "Proof copy before each campaign" changes the hours, and 0 turns it off.
- Black Friday & Holiday Sale. One-click draft builder for the annual 25% off TES Merch sale (`STORM25SAVE`, Nov 27 – Dec 31).
- Active readers only. Campaigns go only to people who opened, clicked, signed up, or saved preferences in the last 90 days. Everyone else stays subscribed and still gets order emails. The weekly recap goes to everyone who chose it. Settings > Sending changes the days, and 0 turns the rule off.
- Subscriber manager. You can add, unsubscribe, delete, import Mailchimp CSVs, and export CSV.
- Welcome email + Day-25 reminder. Each new subscriber gets a one-time 10% code (`STORM-XXXXXX`). The code is locked to their email, works once, works on a first order only, and expires after 30 days. If the code is unused after 25 days (5 days left), an automated reminder email goes out.
- 10% popup. First-time visitors see it after 15 seconds or 40% scroll. After someone closes it, the popup stays hidden for 30 days.
- Abandoned checkout. When a shopper types an email at checkout and does not finish, reminders go out after 1 hour and 24 hours. The link rebuilds the cart.
- Review request. Seven days after an order, the buyer gets star links for each item they have not reviewed. The review page works for guest buyers, because the link carries the order's secret key. Reviews get the Verified Owner badge.
- WooCommerce emails. Order receipts and other store emails use the same header, footer, and colors.
- Checkout opt-in. A newsletter checkbox appears at checkout.
- Google Calendar. Every campaign send appears on the "The EPIC Storm" Google Calendar at its send time. The tick updates the event when the subject, time, or status changes, and adds the final sent and failed counts. Drafts that need your approval show "[NEEDS APPROVAL]" in the title. If you delete a campaign, its event goes away. Per-subscriber emails (welcome, cart, review) do not go on the calendar.
- Mention Alerts. Every day at 7:00 AM, one email to Bryant lists new public mentions of "Bryant Cook", "The EPIC Storm", "theepicstorm", and "Legacy TES". A name also matches with "_", "-", ".", or nothing between its words, so "bryant cook" finds Bryant_Cook and BryantCook. It searches Bluesky and YouTube, and it reads four Google Alerts RSS feeds ("Bryant Cook", "The EPIC Storm", "Legacy TES", and links to theepicstorm.com) that cover websites, Reddit, and the X and Facebook posts that Google finds. Days with nothing new send no email. The theepicstorm alert must keep its quotes: `("theepicstorm" OR "theepicstorm.com") -site:theepicstorm.com`. Without quotes, Google reads it as "the epic storm" and returns weather news. Muted channels, blocked words, and the Magic-word filter are on Campaigns > Mention Alerts. Reddit blocks logged-out searches, and X and Facebook have no free search, so Google Alerts covers them.
- Podcast Share Alert. When a scheduled Eternal Glory Podcast share has not started 20 minutes after its time (the Mac is off), or the Mac goes quiet during it, one email tells Bryant. The Mac reports through TES Social (`/share/watch`).
- Failure Alert. The Mac empties the notification queues every 5 minutes and shows red cards. If a failure waits 30 minutes, the Mac is off or offline, and one plain email tells Bryant. While the Mac is away, the server also looks for PHP crashes and a home page that is down. `tes-mailer/bots_queue.txt` on the server is a link to the queue of the bots account. This cannot send when the whole server is down.
- Weekly Business Report. Every Monday at 8:00 AM, one email to Bryant shows the last full week (Monday to Sunday). Store: net sales, orders, average order, items sold, new customers, welcome codes used, refunds, and the top 5 products. YouTube: views, watch hours, net subscribers, likes, comments, shares, and the top 5 videos. Email: new subscribers, unsubscribes, people who opened or clicked, carts saved by reminders, and each campaign sent. Site: product reviews and public mentions. Each number shows the change from the week before and from the same week last year. Each section has one table. Under each metric's week line, a month line shows the month so far against the same days of the month before and of the same month last year (for example, Dec 1 – 13 against Nov 1 – 13 and Dec 1 – 13, 2025). In the week that ends a month, the month line shows that full month against the full month before and the same month last year. The store and YouTube parts add the year to date. YouTube numbers come from the YouTube Analytics API with the sign-in of the YouTube dashboard (yt.theepicstorm.com). YouTube counts views about 3 days late, so that part covers the latest 7 days that YouTube finished counting. Settings are on Campaigns > Weekly Business Report. A Gmail filter can match `list:report.theepicstorm.com`.
- New guide announcement & guide version updates. Publishing a new sideboard guide creates a full-list announcement draft and sends a push. Adding a new version row to an existing sideboard guide's `sideboard_guide_versions` repeater automatically queues an update alert to past buyers of that guide.

## How sending works

- The server crontab runs `wp tes-mailer tick` every 5 minutes. WP-Cron is the backup.
- The limit is 90 emails per hour in total, because DreamHost allows about 100. The newsletter uses at most 70 per hour, so 20 stay free for order emails. A 2,210-person newsletter takes about 32 hours.
- Each email gets a DKIM signature (proof that it came from theepicstorm.com), a one-click unsubscribe header for Gmail and Yahoo, and a plain-text version.
- To move hosts, copy the plugin and its database tables. If the new host blocks PHP mail, set "Send through" to an SMTP mailbox in Settings.

## DNS records (Cloudflare)

WP Admin > TES Mailer > Dashboard shows the three TXT records and whether each one is live. Run `wp tes-mailer dns` to print them. When the DKIM record is live, signing starts by itself.

## Commands

Run these with WP-CLI and PHP 8.3 on the server:

```bash
W="/usr/local/php83/bin/php /usr/local/wp/php/boot-fs.php"
$W tes-mailer status                     # counts, queue, DNS checks
$W tes-mailer tick                       # one queue run
$W tes-mailer generate --force           # rebuild next month's draft
$W tes-mailer generate --yearly --force  # build/rebuild the Year in Storm annual recap
$W tes-mailer generate --sale            # create a Black Friday / Holiday Sale draft
$W tes-mailer generate --weekly [--period=YYYY-MM-DD] [--force]  # build the weekly recap
$W tes-mailer test <campaign-id|welcome|prefs_link|coupon_reminder|abandoned|post_purchase|guide_update|wc> --to=you@example.com
$W tes-mailer import <file.csv> [--status=subscribed]
$W tes-mailer dns                        # DNS records to add
$W tes-mailer calendar [--force]         # sync campaign sends to Google Calendar now
$W tes-mailer mentions --dry-run --days=30      # list new mentions; send nothing
$W tes-mailer mentions --test --all --days=60   # send a [TEST] Mention Alerts email; marks nothing as sent
$W tes-mailer report --dry-run                  # print last week's report numbers; send nothing
$W tes-mailer report --test --week=2026-11-23   # send a [TEST] report for the week with that day
```

## Deploy

```bash
./deploy.sh
```

The script copies the plugin to the server and checks every PHP file with PHP 8.3.

## Where things live

- Plugin code: `includes/`. Email HTML: `includes/class-templates.php`. Email design uses inline styles, because email apps ignore most stylesheets. The website never uses inline styles.
- Website styles for the form, popup, review page, and preferences page: `The-EPIC-Storm/assets/scss/partials/_mailer.scss`.
- Footer form: `The-EPIC-Storm/inc/section-templates/section_footer-mailing-list.php`.
- Google Calendar token: `~/tes-mailer/google-calendar.json` on the server (mode 600, never in git). It holds a copy of `token_calendar.json` from `~/TES-Video-Calendar/` on the bots server, plus the `calendar_id` of "The EPIC Storm". If Google sign-in fails, you get a Mac push. Copy a fresh token there and run `wp tes-mailer calendar`.
- Mac pushes: `~/tes-mailer/notifications_queue.txt` on the server, read by `~/bin/YouTube/poll_yt_notifications.sh`. A push that asks for approval ends with `campaign:<id>` or `review:<id>`, which puts Approve and Deny buttons on the Mac card. The buttons run `wp tes-mailer decide`.

## Where settings live

Each email keeps its settings on its own page under Campaigns. The Recurring emails table holds the monthly newsletter, Year in Storm, Sleeve Report, Black Friday sale, weekly recap, Coming Up on the Channel, and Mention Alerts. The Triggers table holds the welcome, reminder, cart, review, sideboard guide, and preferences link emails. Each page has the subject lines, copy, schedule, a live preview, and a test button. The Settings page keeps only shared items: sending, the send time for scheduled emails, the YouTube key, the signup popup, the checkout checkbox, and advanced options.
