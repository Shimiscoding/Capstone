# Analytics reports

The administrator analytics page uses `App\Services\AnalyticsReport` and the
existing `DashboardController::analytics` authorization gate. It reads existing
ticket data; no migration or payment workflow is required.

All sections share the issue-date range, payment status and vehicle filters.
The Report period dropdown uses Manila calendar boundaries. Editing a date selects
Custom dates. Dropdown changes apply automatically; date changes wait 400 ms and
require a complete valid range. Selecting Custom dates alone focuses the start
date without submitting. Reset clears all filters. Without JavaScript an Update
report button remains available. The
toolbar occupies one desktop row and wraps when its available width is narrow.
Custom periods include both dates,
with today's endpoint capped at generation time. The previous period has the same
elapsed duration and filters. All-time reports do not show a comparison.

Paid means the current `paid` status; other statuses remain unpaid, matching the
existing report. Amounts are assessed fines, not cash collections. Unpaid aging
uses Manila calendar days as of generation, including for historical issue-date
filters. Location rankings decrypt ticket location text in chunks; officer GPS
is not used. Different spellings can remain separate. Enforcer volume describes
recorded activity and is not a standalone performance score.

Violation groups count distinct tickets per group, so percentages can sum above
100%. Named common groups remain grouped. Offenses formerly grouped under Others
use their historical description snapshot, with catalog description or remarks
as fallbacks. Records without any specific detail say "Violation details not recorded".
No stored ticket or catalog entry is changed.
Older form-only checkbox lists are expanded for reporting only when every
comma-separated entry is a recognized historical option, including Expired
driver's license. Standard aliases, capitalization and whitespace share one
ranking (for example, Illegal Parking and Illegal parking). Each ticket counts
once in each named group even when a group also appears in a separate offense
item. Section-linked descriptions and custom prose containing commas remain
intact. Aggregation runs in the existing bounded ticket chunks with eager-loaded
offense evidence; ticket totals, fine totals and stored snapshots are unchanged.

Violation rankings show ten groups per page by default and clamp invalid pages.
View all / Show fewer is available for violation rankings and for vehicle,
location and enforcer summaries exceeding five entries. Full lists scroll within
their panels. The whitelisted comma-separated `expand` GET parameter preserves
these choices alongside report filters and chart preferences. Activity data and
all four aging bands are already available in full. Vehicle categories are named
individually; no aggregate Other vehicle types row is used.

Print report and Ctrl/Cmd+P open the section chooser. None of the eight sections
is initially selected. Select all, Clear all and Cancel are available; Print
selected is disabled at zero selections. The printout includes only chosen
sections, all their filtered rows (including collapsed rows and other ranking
pages), the report heading, date range, filters, generation time and attribution.
Activity printing includes both its chart and complete data table. After print
or cancellation the activity disclosure and chart return to their screen state.
Browser-menu printing falls back to all sections. The activity chart retains its
semantic data-table fallback when its external library cannot load.

## Verification

- `php artisan test --filter='AnalyticsTest|NormalizedTicketTest|WebsiteRoleAccessTest'`:
  38 tests, 422 assertions passed, including the combined descriptions from the
  reported screenshot, per-ticket deduplication, paid filtering, unchanged stored
  records/fines, and preservation of comma-containing custom/section descriptions.
- `npm run build`: passed.
- `node --check public/js/analytics-reports.js`: passed.
- Pint on `AnalyticsReport.php`, `AnalyticsTest.php` and
  `scripts/preview_analytics.php`: passed.
- Independent static UI review: no actionable defects; new chooser shell uses
  runtime palette/radius tokens. Calibration used a temporary one-file CSS copy
  outside the project in the shared visualization workspace; a planted button
  weight of 300 instead of 600 was detected. This proves only static style review,
  not runtime scrolling, interaction, or print pagination.
- Browser: verified the chooser, disabled zero-selection submission, selection
  counts, and complete expanded collections in the fictional preview. Native
  print preview/cancellation and the chooser's phone interaction check could not
  be completed reliably during the original printing update. Print CSS and
  lifecycle handlers were independently inspected; physical output is unverified.
- Scroll regression: the View all / Show fewer controls contain their absolute
  screen-reader labels through `position: relative`. Previously those labels
  extended the outer document beyond the viewport even though the report uses
  the shared internal content scroller. For This year, the reproduced outer
  scroll height fell from 2276px to 720px in a 1280×720 viewport. Both This year
  and All time now keep document dimensions equal to the viewport at 1280×720
  and 390×844, while the report and wide data tables retain their own scrolling.
  An independent static check found no effects on layout, labels, focus or print.
- The prior premium audit JSON is historical; it was not regenerated because the
  available Python executable could not run in this environment.

Run `php scripts/preview_analytics.php` to regenerate labeled fictional previews
in `public/demos/analytics-updated-*.html`. The script migrates and seeds only an
in-memory SQLite database, leaving application records unchanged. These preview
files include dedicated `year` and `all` fixtures for the scroll regression.
These previews are static: real filter and pagination requests require signing in to the
application. Browser screenshots are in
`storage/app/private/analytics-verification/`.
