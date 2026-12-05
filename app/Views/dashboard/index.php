<section id="app" class="<?= $isAdmin ? 'admin-workspace' : 'staff-workspace' ?>">
    <script>
        window.greenPulse = <?= json_encode(['baseUrl' => url('api'), 'csrf' => $csrfToken, 'userId' => (int) $user['id'], 'isAdmin' => $isAdmin], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    </script>
    <aside id="sidebar" aria-label="GreenPulse navigation">
        <button class="sidebar-close" type="button" id="sidebar-close" aria-label="Close navigation">Close menu &times;</button>
        <a class="brand" href="<?= e(url()) ?>" aria-label="GreenPulse home">
            <span class="sidebar-brand-mark"><?= view('partials/icon', ['name' => 'leaf']) ?></span>
            <span>GreenPulse<small>GROW WITH INSIGHT</small></span>
        </a>
        <div class="sidebar-workspace">
            <span class="workspace-icon"><?= view('partials/icon', ['name' => 'leaf']) ?></span>
            <span><small>YOUR GREENHOUSE</small><strong>Greenhouse A</strong></span>
        </div>
        <nav class="sidebar-navigation" aria-label="Workspace sections">
        <?php
        $navigationGroups = ['Workspace' => [
            ['dash', 'Dashboard', 'grid'], ['history', 'Historical telemetry', 'chart'], ['act', 'Actuators', 'controls'],
            ['alerts', 'Alert log', 'bell'], ['reports', 'Reports', 'chart'],
            ['devices', 'Devices', 'device'],
        ]];
        if ($isAdmin) {
            $navigationGroups['Administration'] = [['admin', 'Admin management', 'users'], ['activity', 'Activity log', 'activity'], ['operations', 'Email & backups', 'mail']];
        }
        $navigationGroups['Account'] = [['profile', 'Profile', 'user'], ['settings', 'Settings', 'settings']];
        foreach ($navigationGroups as $groupLabel => $navigation): ?>
            <div class="sidebar-group" role="group" aria-label="<?= e($groupLabel) ?>">
                <span class="nav-caption" aria-hidden="true"><?= e($groupLabel) ?></span>
                <?php foreach ($navigation as [$target, $label, $icon]): ?>
                    <button class="nav<?= $target === 'dash' ? ' on' : '' ?>" type="button" data-v="<?= e($target) ?>" <?= $target === 'dash' ? 'aria-current="page"' : '' ?> <?= $target === 'admin' ? 'id="admin-nav"' : '' ?>>
                        <span class="nav-icon"><?= view('partials/icon', ['name' => $icon]) ?></span><span><?= e($label) ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        </nav>
        <div class="sidebar-footer">
            <div class="sidebar-account">
                <span class="sidebar-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($user['full_name'], 0, 1, 'UTF-8'), 'UTF-8')) ?></span>
                <span class="sidebar-account-copy"><strong><?= e($user['full_name']) ?></strong><small><?= e($user['role'] ?? 'Farm Staff') ?></small></span>
            </div>
            <form method="post" action="<?= e(url('logout')) ?>"><input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>"><button class="sidebar-signout" type="submit" aria-label="Sign out" title="Sign out"><?= view('partials/icon', ['name' => 'logout']) ?></button></form>
        </div>
    </aside>
    <main class="container-fluid">
        <div class="top">
            <div>
                <button class="mobile-menu" type="button" id="mobile-menu" aria-label="Toggle navigation" aria-expanded="false">&#9776;</button>
                <span class="eyebrow"><?= $isAdmin ? 'GreenPulse workspace' : 'Staff workspace' ?></span>
                <h2 id="title">Greenhouse A</h2>
                <span class="live"><span class="dot"></span><span id="upd">Loading readings...</span></span>
            </div>
            <div class="user">
                <button class="notification-bell" type="button" id="notification-bell" aria-label="Unread alerts"><?= view('partials/icon', ['name' => 'bell']) ?> <span id="unread-count">0</span></button>
                <div class="user-copy">
                    <div class="user-name"><?= e($user['full_name']) ?></div>
                    <div class="account-role"><?= e($user['role'] ?? 'Farm Staff') ?></div>
                </div>
                <div class="av" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($user['full_name'], 0, 1, 'UTF-8'), 'UTF-8')) ?></div>
                <button class="btn btn-outline-success btn-sm theme-toggle" type="button" data-theme-toggle aria-label="Switch to dark mode">Dark mode</button>
            </div>
        </div>
        <p class="demo-note dashboard-part" role="status"><?= $isAdmin ? 'Readings are stored when your device sends telemetry. Commands remain pending until the device acknowledges them.' : 'Your daily greenhouse check: review the readings, follow up on alerts, and check the cooling fan.' ?></p>
        <p id="api-message" class="notice hide" role="status" aria-live="polite"></p>
        <?php if ($notice !== ''): ?><p class="notice dashboard-notice" role="status"><?= e($notice) ?></p><?php endif; ?>

        <section class="dashboard-part" aria-label="Environmental monitoring">
            <div class="section-heading">
                <div><h3><?= $isAdmin ? 'Environmental monitoring' : 'Air & climate' ?></h3><p class="sub">Current readings and lettuce growing targets · Greenhouse A</p></div>
                <span class="tag warn" id="device-status">Waiting for device</span>
            </div>
            <div class="row g-3" id="gauges"></div>
        </section>

        <section class="dashboard-part water-monitoring" aria-labelledby="water-monitoring-heading">
            <div class="section-heading">
                <div><h3 id="water-monitoring-heading">Water monitoring</h3><p class="sub">pH and reservoir temperature</p></div>
            </div>
            <div class="row g-3" id="water-chemistry"><p class="sub">Waiting for sensor readings...</p></div>
        </section>

        <section class="dashboard-part dashboard-shortcuts" aria-label="Explore your greenhouse">
            <button type="button" class="dashboard-shortcut" data-v="history">
                <span class="shortcut-icon"><?= view('partials/icon', ['name' => 'chart']) ?></span>
                <span><strong>Historical telemetry</strong><small>Explore trends, filter dates, and export readings.</small></span><span aria-hidden="true">&rarr;</span>
            </button>
            <button type="button" class="dashboard-shortcut" data-v="alerts">
                <span class="shortcut-icon"><?= view('partials/icon', ['name' => 'bell']) ?></span>
                <span><strong>Alert log</strong><small id="alert-summary">Review and manage sensor alerts.</small></span><span aria-hidden="true">&rarr;</span>
            </button>
            <button type="button" class="dashboard-shortcut" data-v="act">
                <span class="shortcut-icon"><?= view('partials/icon', ['name' => 'controls']) ?></span>
                <span><strong>Actuator control</strong><small>Check cooling fan status and manage its mode.</small></span><span aria-hidden="true">&rarr;</span>
            </button>
            <?php if (!$isAdmin): ?>
            <button type="button" class="dashboard-shortcut" data-v="reports">
                <span class="shortcut-icon"><?= view('partials/icon', ['name' => 'chart']) ?></span>
                <span><strong>Daily reports</strong><small>Review daily summaries and download a report.</small></span>
            </button>
            <?php endif; ?>
        </section>

        <section class="dashboard-part hide" data-views="history" aria-label="Historical telemetry">
            <div id="chart-column">
                <div class="card h-100">
                    <div class="ch">
                        <div><h3>Historical telemetry</h3><p class="sub" id="history-status">Stored readings by sensor</p></div>
                        <div class="chart-controls">
                            <div class="seg" id="sensor-select" aria-label="Select chart sensor">
                                <?php foreach ($thresholds as $index => $sensor): ?>
                                <button class="<?= $index === 0 ? 'on' : '' ?>" type="button" data-sensor="<?= e($sensor['name']) ?>" data-key="<?= e($sensor['key']) ?>" aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>"><?= e(['temperature' => 'Air temp', 'humidity' => 'Humidity', 'ph' => 'pH', 'water_temperature' => 'Water temp'][$sensor['key']]) ?></button>
                                <?php endforeach; ?>
                            </div>
                            <div class="seg" id="rng" aria-label="Chart time range"><button class="on" type="button" data-h="24">24 h</button><button type="button" data-h="168">7 d</button><button type="button" data-h="720">30 d</button></div>
                            <label class="date-range">From <input id="chart-date-from" type="date" aria-label="Start date"></label>
                            <label class="date-range">To <input id="chart-date-to" type="date" aria-label="End date"></label>
                            <button class="btn btn-outline-success btn-sm" id="export-chart" type="button">Export CSV</button>
                        </div>
                    </div>
                    <div class="trend-summary" id="trend-summary" aria-label="Selected range statistics"></div>
                    <div class="chart-tools">
                        <label><input id="chart-target" type="checkbox" checked> Show growing target</label>
                        <label><input id="chart-autoscale" type="checkbox"> Focus on variation</label>
                        <button class="btn btn-outline-success btn-sm" id="history-live" type="button" aria-pressed="true">Live history: on</button>
                        <button class="btn btn-outline-success btn-sm" id="refresh-history" type="button">Refresh now</button>
                    </div>
                    <svg class="chart" id="chart" viewBox="0 0 640 260" role="img" aria-label="Sensor readings over time" aria-describedby="chart-help"></svg>
                    <p class="sub" id="chart-help">Move across the chart to inspect a sample. Tap or click to pin it. Use the slider or arrow keys to explore.</p>
                    <div class="chart-inspector">
                        <div id="chart-inspection" role="status" aria-live="polite">Choose a point to see its details.</div>
                        <label class="sample-scrubber" for="chart-scrubber">Explore samples<input id="chart-scrubber" type="range" min="0" max="0" value="0" disabled></label>
                        <button class="text-btn" id="chart-unpin" type="button" disabled>Unpin sample</button>
                    </div>
                    <div class="leg"><span id="chart-legend"><i style="background:#2F6B3A"></i>Temperature (&deg;C)</span></div>
                    <div class="history-table-heading"><h4>Recorded readings</h4><p class="sub">Latest 100 raw readings. The chart above summarizes the full range; CSV includes every reading. The range column shows your current target.</p></div>
                    <div class="wrap record-table" role="region" aria-label="Recorded readings" tabindex="0"><table><thead><tr><th>Date &amp; time</th><th>Sensor</th><th>Reading</th><th>Range</th></tr></thead><tbody id="history-rows"></tbody></table></div>
                    <button class="btn btn-outline-success btn-sm" id="export-history" type="button">Export readings CSV</button>
                </div>
            </div>
        </section>

        <section class="dashboard-part hide" data-views="act" aria-label="Actuator control">
            <div id="actuator-column">
                <div class="card h-100" id="actuators">
                    <h3>Actuator control</h3>
                    <p class="sub">Monitor your cooling fan and switch between automatic and manual control.</p>
                    <p class="sub">ON / OFF is the controller-reported relay output. Fan rotation is not monitored; check the physical fan to confirm it is running.</p>
                    <p class="sub">With firmware v3, automatic cooling continues offline using the last thresholds received since startup. A missing or stale air-temperature reading stops the fan. Dashboard state is unknown until the device reports again.</p>
                    <div class="act" id="act"></div>
                </div>
            </div>
        </section>

        <section class="card dashboard-part hide" data-views="alerts" id="alert-log" aria-labelledby="alerts-heading">
            <div class="ch"><div><h3 id="alerts-heading">Alert log</h3><p class="sub">Review the latest 200 events, acknowledge issues, and resolve alerts.</p></div></div>
            <label class="filter-label">Level <select id="alert-filter"><option value="all">All levels</option><option value="w">Warning</option><option value="b">Critical</option><option value="i">Info</option></select></label>
            <div class="wrap">
                <table>
                    <thead><tr><th>Date &amp; time</th><th>Level</th><th>Sensor / device</th><th>Event</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody id="alerts"></tbody>
                </table>
            </div>
        </section>

        <?php if ($isAdmin): ?>
        <section class="card admin-panel hide" id="admin-panel">
            <div class="ch">
                <div><h3>Admin management</h3><p class="sub">Manage farm accounts and access roles.</p></div>
                <button class="btn btn-success small-btn" id="add-user" type="button">Add user</button>
            </div>
            <p class="sub">New registrations appear here after email verification. Click Approve for a Pending account to allow sign-in. At least one administrator must remain.</p>
            <div class="wrap">
                <table>
                    <thead><tr><th>Name</th><th>Email</th><th>Access</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody id="users"></tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <section class="card hide view-panel" id="profile-panel" aria-labelledby="profile-heading">
            <h3 id="profile-heading">Profile</h3>
            <p class="sub">Your GreenPulse account details.</p>
            <button class="btn btn-outline-danger btn-sm" id="logout-all" type="button">Sign out all devices</button>
            <p class="sub">Ends all sessions and remembered logins, including this browser.</p>
            <div class="profile-details">
                <p><strong>Full name: </strong><span><?= e($user['full_name']) ?></span></p>
                <p><strong>Email: </strong><span><?= e($user['email']) ?></span></p>
                <p><strong>Role: </strong><span><?= e($user['role'] ?? 'Farm Staff') ?></span></p>
            </div>
        </section>

        <section class="card hide view-panel" id="settings-panel" aria-labelledby="settings-heading">
            <h3 id="settings-heading">Settings</h3>
            <p class="sub"><?= $isAdmin ? 'Manage greenhouse sensor thresholds and appearance.' : 'View the growing targets set by your administrator and choose your display theme.' ?></p>
            <?php if ($isAdmin): ?>
            <form class="threshold-form" method="post" action="<?= e(url('dashboard/thresholds')) ?>">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <h4>Sensor thresholds</h4>
                <?php foreach ($thresholds as $sensor): ?>
                <div class="threshold-row"><strong><?= e($sensor['name']) ?><?= $sensor['unit'] !== '' ? ' (' . e($sensor['unit']) . ')' : '' ?></strong>
                    <label>Minimum<input name="<?= e($sensor['key']) ?>_min" type="number" step="any" min="<?= e($sensor['min']) ?>" max="<?= e($sensor['max']) ?>" value="<?= e($sensor['low']) ?>" required></label>
                    <label>Maximum<input name="<?= e($sensor['key']) ?>_max" type="number" step="any" min="<?= e($sensor['min']) ?>" max="<?= e($sensor['max']) ?>" value="<?= e($sensor['high']) ?>" required></label>
                </div>
                <?php endforeach; ?>
                <button class="btn btn-success small-btn" type="submit">Save thresholds</button>
            </form>
            <?php else: ?>
            <div class="staff-targets">
                <?php foreach ($thresholds as $sensor): ?>
                <div><strong><?= e($sensor['name']) ?></strong><span><?= e($sensor['low']) ?>–<?= e($sensor['high']) ?> <?= e($sensor['unit']) ?></span></div>
                <?php endforeach; ?>
            </div>
            <p class="sub">Contact your administrator if a growing target needs to change.</p>
            <?php endif; ?>
            <?php if ($isAdmin): ?><?= view('dashboard/calibration') ?><?php endif; ?>
            <div class="settings-option">
                <div><strong>Appearance</strong><p class="sub">Switch between light and dark mode.</p></div>
                <button class="btn btn-outline-success btn-sm theme-toggle" type="button" data-theme-toggle aria-label="Switch to dark mode">Dark mode</button>
            </div>
        </section>

        <section class="card hide view-panel" id="devices-panel"><h3>Devices</h3><p class="sub">Registered greenhouse hardware and its last contact.</p>
    <div class="wrap"><table><thead><tr><th>Device</th><th>Type</th><th>Status</th><th>Last contact</th></tr></thead><tbody id="device-rows"></tbody></table></div>
    <?php if ($isAdmin): ?>
    <button class="btn btn-outline-success btn-sm" id="rotate-device-key" type="button">Generate / replace device key</button>
    <p class="sub">Replacing the key disconnects clients using the old key. Copy the new key into your ESP32 configuration; it is shown only once.</p>
    <output id="device-key" style="overflow-wrap:anywhere" aria-live="polite"></output>
    <?php endif; ?>
</section>
        <section class="card hide view-panel" id="reports-panel"><div class="ch"><div><h3>Reports</h3><p class="sub">Daily sensor summaries and cooling fan runtime for your selected dates.</p></div><button class="btn btn-outline-success btn-sm" id="print-report" type="button">Print / Save PDF</button></div>
            <form id="summary-form" class="report-controls">
                <label>Summary from<input id="report-from" type="date" required></label>
                <label>Through<input id="report-to" type="date" required></label>
                <button class="btn btn-success btn-sm" type="submit">Load daily report</button>
                <button class="btn btn-outline-success btn-sm" id="export-summary" type="button">Export summary CSV</button>
            </form>
            <p class="sub" id="summary-method">Daily averages and estimated durations. Dates use Asia/Manila.</p>
            <div class="wrap record-table" role="region" aria-label="Daily sensor report" tabindex="0"><table><thead><tr><th>Day</th><th>Sensor</th><th>Samples</th><th>Average</th><th>Min / max</th><th>Outside ideal</th><th>Unknown time</th></tr></thead><tbody id="daily-sensors"></tbody></table></div>
            <h4>Actuator runtime</h4><div class="wrap record-table" role="region" aria-label="Actuator runtime report" tabindex="0"><table><thead><tr><th>Day</th><th>Actuator</th><th>Estimated ON time</th><th>Unknown time</th></tr></thead><tbody id="daily-runtime"></tbody></table></div>
        </section>
        <?php if ($isAdmin): ?>
        <section class="card hide view-panel" id="activity-panel"><h3>Activity log</h3><p class="sub">Account, threshold, device key, and actuator changes. Passwords and keys are never recorded here.</p>
            <div class="wrap record-table" role="region" aria-label="Activity log" tabindex="0"><table><thead><tr><th>Date &amp; time</th><th>Who</th><th>Action</th><th>Record</th><th>Changes</th></tr></thead><tbody id="activity-rows"></tbody></table></div>
            <button id="activity-more" class="btn btn-outline-success btn-sm" type="button">Load older activity</button>
        </section>
        <section class="card hide view-panel" id="operations-panel"><div class="ch"><div><h3>Email &amp; backups</h3><p class="sub">Check email delivery, process greenhouse alerts, and protect your stored readings.</p></div><button id="refresh-operations" class="btn btn-outline-success btn-sm" type="button">Refresh status</button></div>
            <div class="operations-grid">
                <article class="operations-card"><h4>Email notifications</h4><p id="email-readiness" class="sub">Loading email configuration…</p>
                    <div class="operations-actions"><button class="btn btn-outline-success btn-sm" type="button" data-operation="smtp" disabled>Check SMTP</button><button class="btn btn-outline-success btn-sm" type="button" data-operation="test-email" disabled>Send me a test email</button><button class="btn btn-success btn-sm" type="button" data-operation="notifications" disabled>Process alert emails</button></div>
                    <p class="sub">Check SMTP tests the connection without sending mail. Test emails go to your signed-in account. Processing alerts sends eligible notifications to the configured recipients.</p>
                </article>
                <article class="operations-card"><h4>Database backups</h4><p id="backup-readiness" class="sub">Loading backup status…</p>
                    <div class="operations-actions"><button class="btn btn-success btn-sm" type="button" data-operation="backup" disabled>Create verified backup</button></div>
                    <p class="sub">Creates a compressed backup and checks it by restoring into a temporary database. Your live data stays in place.</p>
                </article>
            </div>
            <p id="operations-feedback" class="notice hide" role="status" aria-live="polite"></p>
            <p class="sub">Alert emails go to active administrators automatically when the server notification task is running. Check its last run below. These buttons run once; automatic backups need a separate schedule.</p>
            <h4>Last maintenance runs</h4><div id="maintenance-status" aria-live="polite"></div>
            <h4>Saved backups</h4><div class="wrap"><table><thead><tr><th>Backup file</th><th>Created (PHT)</th><th>Size</th><th>Checksum</th></tr></thead><tbody id="backup-rows"></tbody></table></div>
            <h4>Recent email deliveries</h4><div class="wrap"><table><thead><tr><th>Recipient</th><th>Event</th><th>Status</th><th>Attempts</th><th>Sent</th></tr></thead><tbody id="delivery-rows"></tbody></table></div>
        </section>
        <?php endif; ?>
    </main>
</section>
<div class="notification-popover hide" id="notification-popover" role="status"></div>
<?php if ($isAdmin): ?>
<dialog id="user-dialog">
    <form id="user-form" method="dialog">
        <h2 id="user-dialog-title">Add user</h2>
        <label for="user-name">Full name<input class="form-control" id="user-name" name="name" required></label>
        <label for="user-email">Email<input class="form-control" id="user-email" name="email" type="email" required></label>
        <label for="user-role">Role<select class="form-select" id="user-role"><option>Farm Staff</option><option>Administrator</option></select></label>
        <label for="user-status">Account status<select class="form-select" id="user-status"><option>Active</option><option>Pending</option><option>Suspended</option><option>Rejected</option></select></label>
        <?= view('partials/password-field', ['id' => 'user-password', 'label' => 'Password (leave blank to keep existing)', 'autocomplete' => 'new-password', 'minlength' => 8, 'required' => false]) ?>
        <p id="user-error" role="alert"></p>
        <div class="dialog-actions">
            <button class="btn btn-outline-secondary" id="cancel-user" type="button">Cancel</button>
            <button class="btn btn-success small-btn" type="submit">Save user</button>
        </div>
    </form>
</dialog>
<?php endif; ?>
<dialog id="confirm-password-dialog">
    <form id="confirm-password-form" method="dialog">
        <h2>Confirm your password</h2><p class="sub">Required for account security and administrator changes. Confirmation lasts five minutes.</p>
        <?= view('partials/password-field', ['id' => 'confirm-password-input', 'label' => 'Your current password', 'autocomplete' => 'current-password', 'required' => true, 'minlength' => null]) ?>
        <p id="confirm-password-error" role="alert"></p>
        <div class="dialog-actions"><button class="btn btn-outline-secondary" id="cancel-confirm-password" type="button">Cancel</button><button class="btn btn-success" type="submit">Confirm</button></div>
    </form>
</dialog>
