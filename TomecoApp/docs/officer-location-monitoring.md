# Officer Location Monitoring

## Deployment

1. Set the Reverb and Google Maps values documented in `.env.example`.
2. Enable the Maps JavaScript API and Geocoding API for `GOOGLE_MAPS_BROWSER_KEY`, and restrict the key to the production web origins and those APIs. Geocoding supports map search and legacy name-based time-out remarks. See the [Google Maps geocoding setup](https://developers.google.com/maps/documentation/javascript/geocoding#GetStarted).
3. Set `REVERB_ALLOWED_ORIGINS` to the comma-separated TOMECO web origins.
4. Run:

```shell
php artisan migrate --force
npm install
npm run build
php artisan optimize
php artisan reverb:start
```

Use a process supervisor for `php artisan reverb:start` in production. Terminate TLS at the web server or load balancer, and set `REVERB_SCHEME=https` plus the externally reachable host and port.

## Android contract

The Android officer app authenticates with its existing Sanctum token and sends locations only between Time In and Time Out:

```http
POST /api/officer/location
Authorization: Bearer <officer-sanctum-token>
Accept: application/json
Content-Type: application/json

{
  "latitude": 11.2445,
  "longitude": 125.0031,
  "accuracy": 7.5,
  "speed": 3.2,
  "heading": 110,
  "recorded_at": "2026-08-24T13:30:00Z"
}
```

`speed` is meters per second, matching Android `Location.getSpeed()`. `recorded_at` is optional; Laravel's server receipt time is always retained in `updated_at` and is used for live/stale status. The app must stop its `FusedLocationProviderClient` callback and pending network work after a successful Time Out. Laravel independently rejects off-duty submissions, so mobile behavior cannot bypass the privacy rule.

`POST /api/officer/attendance/time-out` accepts `accuracy` in meters along with `latitude` and `longitude`. Send the horizontal accuracy estimate from the same fresh Android fix as the coordinates. The Android app retries once if a fix has coordinates without an accuracy estimate. A time-out request can still record attendance without this field. Mapped-area verification needs an accuracy estimate, so update the Android app before field testing mapped assignments.

Recommended Android behavior is a foreground location service while on duty, a 5–10 second live update target, and bounded retry/backoff while offline. Do not replay points captured after Time Out. A `403` response means tracking must stop; `401` means re-authentication is required; `422` means the GPS payload is invalid; `429` means the sender must back off.

## Data and authorization

The existing project has no separate teams table. A team is the supervisor-led group represented by `users.supervisor_id`; consequently `officer_locations.team_id` references the supervising user. Assigned areas come from `User::assignedAreas()`, including `users.area` and `users.additional_areas`. The removed legacy `badgeNumber` field is not recreated; the UI uses `username` as an optional personnel identifier.

Admins may authorize any `team.{supervisorId}.locations` private channel. Supervisors may authorize only the channel whose ID equals their own user ID. Current-location and history HTTP queries apply the same server-side rule.

## Time-out area remarks

In **Area Assignments → Add area**, enter the assignment name and use **Search map** to find a street, barangay, or landmark. Choose **Pin and radius** for a fixed post. Choose **Draw a boundary** and click each corner in order to cover an irregular zone or a street segment. Open **Area list** to find a saved area, edit its name or coverage, or delete it. Renaming updates current assignments. Confirming deletion removes the area from current assignments, and the next assigned area becomes primary if needed.

For mapped assignments, Laravel checks the saved coverage against the fresh GPS reading at Time Out. The officer is marked inside when the reading is farther inside at least one zone than its reported accuracy radius. The officer is marked outside when the reading and its accuracy radius are clear of all assigned zones and all assignments are mapped. An inconclusive check is marked unverified, for example when the GPS reading or accuracy is missing, the radius overlaps a boundary without a clear match, or an unmapped assignment could still match. Android reports an estimated radius. A near-boundary reading should be reviewed before drawing conclusions.

Select the marker or the officer in the roster to see **Remarks** and the saved time-out GPS accuracy. The marker shows a check mark for **Within assigned area**, an exclamation mark for **Outside assigned area**, or a question mark for **Time-out area unverified**. If the phone supplied coordinates without accuracy, the remarks also describe where the saved point falls relative to the mapped areas. That comparison is provisional. Older records can preview the saved point against current boundaries, which the remarks identify. The original mapped result is saved with attendance. Supervisor-recorded time-outs have no clock-out GPS. When every assignment is still name-only, the existing Google Maps name comparison remains available as a legacy behavior. **Refresh** retries legacy address lookups.

### Field test

1. Map an operational area and assign it to a test enforcer. Map any additional areas assigned to that enforcer as well.
2. With the updated Android app and precise location enabled, time out well inside the boundary. In **Location Monitoring**, select the enforcer and check for “Timed out within” followed by the area name and a separate time-out GPS accuracy reading.
3. On a separate permitted duty date or with another test enforcer, time out far enough outside every assignment that the accuracy radius cannot reach any of them. Expect **Outside assigned area** on the marker and an outside remark in the details.
4. Test a reading whose accuracy radius overlaps a boundary, or record a supervisor Time Out. Expect “Time-out area could not be verified.” with the applicable reason.

## Operations

- Current location: one `officer_locations` row per officer via `updateOrCreate`.
- History: saved after the configured interval or meaningful distance, not on every live update.
- Status: active, delayed, offline, and off-duty thresholds live in `config/officer-location.php`.
- Time Out sets `is_sharing=false` and broadcasts the state immediately.
- Reverb reconnect is automatic through Echo; the dashboard reloads current positions after reconnect to close any event gap.

Route history is available separately at `GET /location-monitoring/officers/{officer}/history?date=YYYY-MM-DD` for an authorized future route-history view.
