@php
    $reportPreparedBy = auth()->user()->fullName ?: 'Administrator';
    $activityRows = $dailyViolations->values();
    $peakActivity = $activityRows->sortByDesc('value')->first();
    $intervalLabel = ['hour' => 'Hourly', 'day' => 'Daily', 'month' => 'Monthly', 'year' => 'Yearly'][$granularity];
    $formatInterval = fn ($date) => \Illuminate\Support\Carbon::createFromFormat('M d, Y H:i', $date, 'Asia/Manila')->format(match ($granularity) {
        'hour' => 'M d, Y h:00 A', 'month' => 'F Y', 'year' => 'Y', default => 'M d, Y',
    });
    $ticketShare = fn ($count) => $summary['total'] ? number_format($count / $summary['total'] * 100, 1) : '0.0';
    $reportComparison = $previousTotal === null ? 'All recorded history; no prior-period comparison.'
        : ($previousTotal > 0 ? number_format(abs($ticketChange), 1).'% '.($ticketChange > 0 ? 'increase' : ($ticketChange < 0 ? 'decrease' : 'change')).' from '.number_format($previousTotal).' tickets in the previous comparable period.'
            : ($summary['total'] ? 'No tickets were recorded in the previous comparable period; percentage change is not applicable.' : 'No tickets were recorded in either comparable period.'));
@endphp
<article class="analytics-print-report" id="analyticsPrintReport" aria-labelledby="analyticsDocumentTitle"
    data-document-title="TOMECO Analytics Report {{ $rangeStart->format('Y-m-d') }} to {{ $rangeEnd->format('Y-m-d') }}">
    <header class="report-letterhead">
        <img src="{{ asset('images/Tomeco_icon.jpg') }}" alt="TOMECO" width="62" height="62">
        <div><p>Republic of the Philippines · City of Tacloban</p><strong>TOMECO</strong><p>Traffic Operations, Management, Enforcement &amp; Control Office</p></div>
        <span class="report-document-type">Operations<br>and analytics</span>
    </header>
    <div class="report-title-block">
        <p class="report-eyebrow">Traffic enforcement · Statistical report</p>
        <h1 id="analyticsDocumentTitle">Traffic Enforcement Analytics Report</h1>
        <p class="report-period">{{ $rangeStart->format('F d, Y') }} – {{ $rangeEnd->format('F d, Y') }}</p>
    </div>
    <dl class="report-metadata">
        <div><dt>Reporting scope</dt><dd>{{ ucfirst($summaryDescription) }} · {{ $statusFilter ? ucfirst($statusFilter).' tickets' : 'All payment statuses' }} · {{ $vehicleFilter ?: 'All vehicle types' }}</dd></div>
        <div><dt>Prepared by</dt><dd>{{ $reportPreparedBy }}</dd></div>
        <div><dt>Generated</dt><dd>{{ $generatedAt->format('F d, Y · h:i A') }} PHT</dd></div>
        <div><dt>Included sections</dt><dd id="analyticsPrintScope">Ticket summary · Ticket activity · Ticket settlement · Most recorded violations · Vehicle breakdown · Recorded locations · Unpaid ticket aging · Enforcer activity</dd></div>
    </dl>

    <section class="report-section" data-print-section="summary">
        <h2>Executive summary</h2>
        <p class="report-lead">For the reporting period and filters above, <strong>{{ number_format($summary['total']) }} {{ $summary['total'] === 1 ? 'ticket was' : 'tickets were' }} issued</strong>.
            @if($summary['total'])Of these, {{ number_format($summary['resolved']) }} {{ $summary['resolved'] === 1 ? 'is' : 'are' }} currently paid and {{ number_format($summary['pending']) }} {{ $summary['pending'] === 1 ? 'remains' : 'remain' }} unpaid. The ticket settlement rate is {{ number_format($settlementRate, 1) }}%.@endif
        </p>
        <table class="report-metrics"><caption>Key report measures</caption><thead><tr><th scope="col">Measure</th><th scope="col" class="report-number">Value</th></tr></thead><tbody>
            <tr><th scope="row">Tickets issued</th><td class="report-number">{{ number_format($summary['total']) }}</td></tr>
            <tr><th scope="row">Paid tickets</th><td class="report-number">{{ number_format($summary['resolved']) }}</td></tr>
            <tr><th scope="row">Unpaid tickets</th><td class="report-number">{{ number_format($summary['pending']) }}</td></tr>
            <tr><th scope="row">Ticket settlement rate</th><td class="report-number">{{ number_format($settlementRate, 1) }}%</td></tr>
            <tr><th scope="row">Total assessed fines</th><td class="report-number">₱{{ number_format($assessedFines, 2) }}</td></tr>
            <tr><th scope="row">Outstanding assessed fines</th><td class="report-number">₱{{ number_format($outstandingFines, 2) }}</td></tr>
            <tr><th scope="row">Enforcers issuing tickets</th><td class="report-number">{{ number_format($activeEnforcers) }}</td></tr>
        </tbody></table>
        <p class="report-note">{{ $reportComparison }} @if($previousTotal !== null)Comparison period: {{ $previousStart->format('M d, Y h:i A') }} – {{ $previousEnd->format('M d, Y h:i A') }} PHT, using equal elapsed duration and the same filters.@endif</p>
    </section>

    <section class="report-section" data-print-section="activity">
        <h2>Ticket activity</h2>
        <p class="report-lead">{{ $intervalLabel }} distribution of tickets by issue date.
            @if($summary['total'] && $peakActivity)The highest interval count was {{ number_format($peakActivity['value']) }} {{ $peakActivity['value'] === 1 ? 'ticket' : 'tickets' }}, recorded {{ $formatInterval($peakActivity['date']) }}{{ $activityRows->where('value', $peakActivity['value'])->count() > 1 ? ' and in other tied intervals' : '' }}.@else No tickets were recorded within this report's filters.@endif
        </p>
        @if($summary['total'] && $activityRows->count())
            @php
                $plotMax = max(1, (int) $activityRows->max('value'));
                $plotX = fn ($i) => 42 + ($activityRows->count() === 1 ? 309 : $i / ($activityRows->count() - 1) * 618);
                $plotY = fn ($value) => 150 - $value / $plotMax * 124;
                $plotPoints = $activityRows->map(fn ($row, $i) => round($plotX($i), 2).','.round($plotY($row['value']), 2))->implode(' ');
                $labelStep = max(1, (int) ceil(($activityRows->count() - 1) / 5));
                $plotTicks = array_values(array_unique([0, (int) ceil($plotMax / 2), $plotMax]));
            @endphp
            <figure class="report-trend">
                <svg viewBox="0 0 700 186" role="img" aria-label="Tickets issued by reporting interval. Exact counts are listed in the following table.">
                    @foreach($plotTicks as $tick)
                        <line x1="42" y1="{{ $plotY($tick) }}" x2="660" y2="{{ $plotY($tick) }}" class="report-chart-grid" />
                        <text x="32" y="{{ $plotY($tick) + 4 }}" text-anchor="end">{{ number_format($tick) }}</text>
                    @endforeach
                    <polyline points="{{ $plotPoints }}" class="report-chart-line" />
                    @foreach($activityRows as $bucket)
                        @if($loop->index % $labelStep === 0 || $loop->last)
                            <text x="{{ $plotX($loop->index) }}" y="173" text-anchor="{{ $loop->first ? 'start' : ($loop->last ? 'end' : 'middle') }}">{{ $bucket['label'] }}</text>
                        @endif
                    @endforeach
                </svg>
                <figcaption>Tickets issued · {{ strtolower($intervalLabel) }} intervals · Philippine time</figcaption>
            </figure>
        @endif
        <table><caption>Complete ticket activity by issue interval</caption><thead><tr><th scope="col">Period (PHT)</th><th scope="col" class="report-number">Issued</th><th scope="col" class="report-number">Paid</th><th scope="col" class="report-number">Unpaid</th></tr></thead><tbody>
            @foreach($activityRows as $bucket)<tr><td>{{ $formatInterval($bucket['date']) }}</td><td class="report-number">{{ number_format($bucket['value']) }}</td><td class="report-number">{{ number_format($bucket['paid']) }}</td><td class="report-number">{{ number_format($bucket['unpaid']) }}</td></tr>@endforeach
        </tbody><tfoot><tr><th scope="row">Total</th><td class="report-number">{{ number_format($summary['total']) }}</td><td class="report-number">{{ number_format($summary['resolved']) }}</td><td class="report-number">{{ number_format($summary['pending']) }}</td></tr></tfoot></table>
        <p class="report-note">Paid and unpaid counts reflect current ticket status, grouped by ticket issue date. They do not represent payments received on those dates.</p>
    </section>

    <section class="report-section" data-print-section="settlement">
        <h2>Ticket settlement</h2>
        <p class="report-lead">{{ number_format($summary['resolved']) }} of {{ number_format($summary['total']) }} selected tickets are paid ({{ number_format($settlementRate, 1) }}%). Outstanding assessed fines total ₱{{ number_format($outstandingFines, 2) }}.</p>
        <table><caption>Current payment status of selected tickets</caption><thead><tr><th scope="col">Payment status</th><th scope="col" class="report-number">Tickets</th><th scope="col" class="report-number">Share of tickets</th></tr></thead><tbody>
            <tr><th scope="row">Paid</th><td class="report-number">{{ number_format($summary['resolved']) }}</td><td class="report-number">{{ $ticketShare($summary['resolved']) }}%</td></tr>
            <tr><th scope="row">Unpaid</th><td class="report-number">{{ number_format($summary['pending']) }}</td><td class="report-number">{{ $ticketShare($summary['pending']) }}%</td></tr>
        </tbody><tfoot><tr><th scope="row">Total</th><td class="report-number">{{ number_format($summary['total']) }}</td><td class="report-number">{{ $ticketShare($summary['total']) }}%</td></tr></tfoot></table>
        <p class="report-note">Total assessed fines: ₱{{ number_format($assessedFines, 2) }}. These are assessed ticket values; this report does not measure cash collections or payment dates.</p>
    </section>

    <section class="report-section" data-print-section="violations">
        <h2>Violation analysis</h2>
        @if($violationTrends->isNotEmpty())<p class="report-lead">The highest-ranked violation category is <strong>{{ $violationTrends->first()->violation_type ?: 'Unrecorded violation type' }}</strong>, appearing on {{ number_format($violationTrends->first()->total) }} selected tickets ({{ $ticketShare($violationTrends->first()->total) }}%).</p>@endif
        <table><caption>All recorded violation categories</caption><thead><tr><th scope="col" class="report-rank">Rank</th><th scope="col">Violation category</th><th scope="col" class="report-number">Tickets</th><th scope="col" class="report-number">Share</th><th scope="col" class="report-number">Paid</th><th scope="col" class="report-number">Unpaid</th></tr></thead><tbody>
            @forelse($violationTrends as $item)<tr><td>{{ $loop->iteration }}</td><td>{{ $item->violation_type ?: 'Unrecorded violation type' }}</td><td class="report-number">{{ number_format($item->total) }}</td><td class="report-number">{{ $ticketShare($item->total) }}%</td><td class="report-number">{{ number_format($item->resolved) }}</td><td class="report-number">{{ number_format($item->total - $item->resolved) }}</td></tr>
            @empty<tr><td colspan="6" class="report-empty">No violation categories recorded for the selected filters.</td></tr>@endforelse
        </tbody></table>
        <p class="report-note">A ticket can include multiple violation categories; category counts and shares must not be added as distinct tickets. {{ number_format($otherViolationTickets) }} selected tickets have no recorded violation group.</p>
    </section>

    <section class="report-section" data-print-section="vehicles">
        <h2>Vehicle analysis</h2>
        @if($vehicleTrends->isNotEmpty())<p class="report-lead">The highest-ranked recorded vehicle type is <strong>{{ $vehicleTrends->first()->vehicle_type ?: 'Vehicle type not recorded' }}</strong>, accounting for {{ number_format($vehicleTrends->first()->total) }} selected tickets ({{ $ticketShare($vehicleTrends->first()->total) }}%).</p>@endif
        <table><caption>Complete vehicle breakdown</caption><thead><tr><th scope="col" class="report-rank">Rank</th><th scope="col">Vehicle type</th><th scope="col" class="report-number">Tickets</th><th scope="col" class="report-number">Share of tickets</th></tr></thead><tbody>
            @forelse($vehicleTrends as $item)<tr><td>{{ $loop->iteration }}</td><td>{{ $item->vehicle_type ?: 'Vehicle type not recorded' }}</td><td class="report-number">{{ number_format($item->total) }}</td><td class="report-number">{{ $ticketShare($item->total) }}%</td></tr>
            @empty<tr><td colspan="4" class="report-empty">No vehicle activity recorded for the selected filters.</td></tr>@endforelse
        </tbody><tfoot><tr><th colspan="2" scope="row">Total</th><td class="report-number">{{ number_format($vehicleTrends->sum('total')) }}</td><td class="report-number">{{ $ticketShare($vehicleTrends->sum('total')) }}%</td></tr></tfoot></table>
    </section>

    <section class="report-section" data-print-section="locations">
        <h2>Location analysis</h2>
        @if($locationTrends->isNotEmpty())<p class="report-lead">The highest-ranked location entry is <strong>{{ $locationTrends->first()->label }}</strong>, with {{ number_format($locationTrends->first()->total) }} selected tickets.</p>@endif
        <table><caption>All recorded location entries</caption><thead><tr><th scope="col" class="report-rank">Rank</th><th scope="col">Recorded location</th><th scope="col" class="report-number">Tickets</th><th scope="col" class="report-number">Share of tickets</th></tr></thead><tbody>
            @forelse($locationTrends as $item)<tr><td>{{ $loop->iteration }}</td><td>{{ $item->label }}</td><td class="report-number">{{ number_format($item->total) }}</td><td class="report-number">{{ $ticketShare($item->total) }}%</td></tr>
            @empty<tr><td colspan="4" class="report-empty">No location activity recorded for the selected filters.</td></tr>@endforelse
        </tbody><tfoot><tr><th colspan="2" scope="row">Total</th><td class="report-number">{{ number_format($locationTrends->sum('total')) }}</td><td class="report-number">{{ $ticketShare($locationTrends->sum('total')) }}%</td></tr></tfoot></table>
        <p class="report-note">Locations are grouped by recorded ticket text. Different spellings may appear separately. An unrecorded location is not evidence of a specific enforcement area.</p>
    </section>

    <section class="report-section" data-print-section="aging">
        <h2>Unpaid ticket aging</h2>
        <p class="report-lead">{{ number_format($aging->sum('total')) }} selected unpaid tickets carry ₱{{ number_format($aging->sum('amount'), 2) }} in outstanding assessed fines as of {{ $generatedAt->format('F d, Y') }}.</p>
        <table><caption>Age of selected unpaid tickets at generation date</caption><thead><tr><th scope="col">Time since issue</th><th scope="col" class="report-number">Tickets</th><th scope="col" class="report-number">Outstanding fines</th></tr></thead><tbody>
            @foreach($aging as $band)<tr><td>{{ $band['label'] }}</td><td class="report-number">{{ number_format($band['total']) }}</td><td class="report-number">₱{{ number_format($band['amount'], 2) }}</td></tr>@endforeach
        </tbody><tfoot><tr><th scope="row">Total</th><td class="report-number">{{ number_format($aging->sum('total')) }}</td><td class="report-number">₱{{ number_format($aging->sum('amount'), 2) }}</td></tr></tfoot></table>
        <p class="report-note">Age is measured in calendar days from ticket issue to the generation date, using Philippine time. These bands do not establish legal due dates or overdue penalties.</p>
    </section>

    <section class="report-section" data-print-section="enforcers">
        <h2>Enforcer activity</h2>
        <p class="report-lead">{{ number_format($activeEnforcers) }} {{ $activeEnforcers === 1 ? 'enforcer is' : 'enforcers are' }} linked to {{ number_format($enforcerTrends->sum('total')) }} selected tickets.</p>
        <table><caption>All enforcers linked to selected tickets</caption><thead><tr><th scope="col" class="report-rank">Rank</th><th scope="col">Enforcer</th><th scope="col" class="report-number">Tickets issued</th><th scope="col" class="report-number">Share of tickets</th></tr></thead><tbody>
            @forelse($enforcerTrends as $item)<tr><td>{{ $loop->iteration }}</td><td>{{ $item->enforcer?->fullName ?: 'Enforcer not recorded' }}</td><td class="report-number">{{ number_format($item->total) }}</td><td class="report-number">{{ $ticketShare($item->total) }}%</td></tr>
            @empty<tr><td colspan="4" class="report-empty">No enforcer-linked activity recorded for the selected filters.</td></tr>@endforelse
        </tbody><tfoot><tr><th colspan="2" scope="row">Tickets linked to enforcers</th><td class="report-number">{{ number_format($enforcerTrends->sum('total')) }}</td><td class="report-number">{{ $ticketShare($enforcerTrends->sum('total')) }}%</td></tr></tfoot></table>
        <p class="report-note">{{ number_format(max(0, $summary['total'] - $enforcerTrends->sum('total'))) }} selected tickets are not linked to a current enforcer account. Ticket volume describes recorded activity; it does not account for assignment, duty hours, or performance quality.</p>
    </section>

    <footer class="report-endnote"><strong>Report basis.</strong> Counts describe recorded tickets within the selected issue-date range and filters. Payment status and assignments reflect the current records at generation time. All rows for included sections are reported, regardless of dashboard pagination. Philippine peso amounts are shown to two decimal places.</footer>
</article>
