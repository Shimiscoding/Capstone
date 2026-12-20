<div class="settings-help" data-settings-help>
    <div class="settings-help-search" data-help-enhancement hidden>
        <label for="settingsHelpSearch">Search help</label>
        <div class="settings-help-search-controls">
            <input type="search" id="settingsHelpSearch" data-help-search autocomplete="off"
                placeholder="Try ticket, attendance, or password" aria-describedby="settingsHelpSearchHint">
            <button type="button" data-help-clear hidden>Clear search</button>
        </div>
        <p id="settingsHelpSearchHint">Search guide titles and answers. Results stay on this page.</p>
        <p class="settings-help-status" role="status" aria-live="polite" aria-atomic="true" data-help-status></p>
    </div>

    <div class="settings-help-empty" data-help-empty hidden>
        <h3>No guides found</h3>
        <p>Try a screen name such as Attendance, ticket, or password, or clear the search to browse all guides.</p>
    </div>

    <section class="settings-help-group" aria-labelledby="helpRecordsHeading" data-help-group data-help-category="Records and reports">
        <h3 id="helpRecordsHeading">Records and reports</h3>
        <div class="settings-help-guides">
            <details data-help-article data-help-keywords="citation ticket number driver plate search filters payment status">
                <summary>Find a violation ticket and review its details</summary>
                <div class="settings-help-answer">
                    <p>Open Violation Records and use <strong>Search records</strong> to find a ticket number, driver, or plate. The list starts with this month’s tickets; change <strong>Issued</strong> to <strong>All time</strong> if you need an older record. You can also filter by violation type and payment status.</p>
                    <p>Select the ticket number or <strong>View Ticket</strong> to open the full ticket. Select a driver’s name to review their violation history.</p>
                    <a href="{{ route('dashboard.violation-records') }}">Open Violation Records</a>
                </div>
            </details>
            <details data-help-article data-help-keywords="analytics report dates vehicle paid unpaid fines print chart totals">
                <summary>Read and filter analytics reports</summary>
                <div class="settings-help-answer">
                    <p>In Analytics Reports, choose a <strong>Report period</strong>, payment status, and vehicle type. For <strong>Custom dates</strong>, enter both From and To dates. The report updates when the filters are valid.</p>
                    <p>Counts follow ticket issue dates and current payment status. Fine amounts are assessed values, not collections by payment date. Use <strong>View activity data</strong> to read the chart’s counts, or <strong>Print report</strong> for a printable view.</p>
                    <a href="{{ route('dashboard.analytics') }}">Open Analytics</a>
                </div>
            </details>
        </div>
    </section>

    <section class="settings-help-group" aria-labelledby="helpStaffHeading" data-help-group data-help-category="Staff and field operations">
        <h3 id="helpStaffHeading">Staff and field operations</h3>
        <div class="settings-help-guides">
            <details data-help-article data-help-keywords="users staff enforcer officer supervisor administrator account add edit status">
                <summary>Find and manage staff accounts</summary>
                <div class="settings-help-answer">
                    <p>Choose the Enforcers, Supervisors, or Admins list under Users. Search for the person and select their name to review their details. Use <strong>Add User</strong> to create an account, or choose <strong>Edit</strong> from an existing row’s actions menu to update it.</p>
                    <p>Check the account’s displayed status when investigating access problems.</p>
                    <div class="settings-help-links">
                        <a href="{{ route('dashboard.users.enforcers') }}">Enforcers</a>
                        <a href="{{ route('dashboard.users.supervisors') }}">Supervisors</a>
                        <a href="{{ route('dashboard.users.admins') }}">Admins</a>
                    </div>
                </div>
            </details>
            <details data-help-article data-help-keywords="area assignment assigned duty coverage operational area enforcer">
                <summary>Assign or change an enforcer’s duty areas</summary>
                <div class="settings-help-answer">
                    <p>In Area Assignments, search for the enforcer or filter by area. Choose <strong>Edit areas</strong> on their row, select up to five distinct duty areas, then select <strong>Save areas</strong>.</p>
                    <p>Use <strong>Add area</strong> to search the map and define coverage with a pin and radius or a drawn boundary. Open <strong>Area list</strong> to find, edit, or delete saved areas. Location Monitoring uses the saved coverage to check the enforcer’s GPS reading at Time Out.</p>
                    <a href="{{ route('area-assignments.index') }}">Open Area Assignments</a>
                </div>
            </details>
            <details data-help-article data-help-keywords="attendance time in time out schedule restrictions working days whole day missed clock">
                <summary>Review attendance and set daily restrictions</summary>
                <div class="settings-help-answer">
                    <p>Open Attendance, find the enforcer, and select their name to review attendance history. Use <strong>Set restrictions</strong> to configure their Time In window, Time Out window, and working days, then select <strong>Save restrictions</strong>.</p>
                    <p>The whole-day workflow allows one Time In and one Time Out per working date, with no midday reset. A missed prior Time Out must be corrected before a new duty can start. Historical Morning and Afternoon labels refer to older records.</p>
                    <a href="{{ route('dashboard.attendance') }}">Open Attendance</a>
                </div>
            </details>
            <details data-help-article data-help-keywords="location monitoring map GPS missing offline delayed off duty phone internet permission mobile">
                <summary>Check a missing, delayed, or offline location</summary>
                <div class="settings-help-answer">
                    <p>Open Location Monitoring and check the officer’s displayed status and latest update. Locations are shared between Time In and Time Out; sharing stops after Time Out. An offline or delayed location is not a current position.</p>
                    <p>For an enforcer who is on duty, check that their mobile app has location permission, the phone’s location service is enabled, and the phone has an internet connection. If updates remain missing, share the screen and exact issue when requesting technical help.</p>
                    <a href="{{ route('location-monitoring.index') }}">Open Location Monitoring</a>
                </div>
            </details>
        </div>
    </section>

    <section class="settings-help-group" aria-labelledby="helpAccountHeading" data-help-group data-help-category="Account and preferences">
        <h3 id="helpAccountHeading">Account and preferences</h3>
        <div class="settings-help-guides">
            <details data-help-article data-help-keywords="my profile photo personal details email password confirm change save">
                <summary>Update your profile or change your password</summary>
                <div class="settings-help-answer">
                    <p>Open <strong>My Profile</strong> to update your personal details and photo. To change your password, enter <strong>New password</strong> and <strong>Confirm password</strong>, then select <strong>Save profile</strong>.</p>
                    <p>Leave both password fields empty when you only want to update other profile details. Follow any field messages shown after saving.</p>
                    <a href="{{ route('profile.edit') }}">Open My Profile</a>
                </div>
            </details>
            <details data-help-article data-help-keywords="notification alerts preferences email overdue reminder administrative recipient settings">
                <summary>Review notification preferences</summary>
                <div class="settings-help-answer">
                    <p>Open the <strong>Notifications</strong> settings tab to review <strong>New violation alerts</strong>, <strong>Overdue fine reminders</strong>, and the <strong>Administrative recipient email</strong>. Select <strong>Save Notifications</strong> to store your preferences.</p>
                    <p>These controls store preferences. A saved preference alone does not confirm that an email or reminder was delivered. If an expected notification is missing, include the alert type and when you expected it when requesting help.</p>
                    <a href="{{ route('dashboard.settings', ['tab' => 'notifications']) }}">Open Notifications settings</a>
                </div>
            </details>
            <details data-help-article data-help-keywords="sign in login log in forgot password reset username email access security">
                <summary>Troubleshoot sign-in problems</summary>
                <div class="settings-help-answer">
                    <p>The sign-in screen accepts your <strong>Username or email</strong> and password. Check the entered account name and Caps Lock. If you have forgotten your password, use <strong>Forgot password?</strong> on the sign-in screen and follow the recovery instructions.</p>
                    <p>If the error mentions an account status or access restriction, have an administrator review the staff account. Changing Security settings does not reset an individual password.</p>
                    <div class="settings-help-links">
                        <a href="{{ route('dashboard.users.enforcers') }}">Review staff accounts</a>
                        <a href="{{ route('dashboard.settings', ['tab' => 'security']) }}">Open Security settings</a>
                    </div>
                </div>
            </details>
        </div>
    </section>

    <aside class="settings-help-support" aria-labelledby="helpSupportHeading">
        <h3 id="helpSupportHeading">When you need technical help</h3>
        <p>Share the screen name, the action you were trying to complete, and the exact error message. Include a screenshot if it helps explain the issue. Never share passwords or verification codes.</p>
    </aside>
</div>
