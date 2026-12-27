<x-filament-panels::page>
    @php
        $inspector = app(\App\Services\DatabaseInspector::class);
        $supported = $inspector->supported();
        $size = static fn (int $bytes): string => $inspector->size($bytes);
        $tabs = ['health' => 'Health', 'browse' => 'Browse'];
    @endphp

    <div class="panel-stack">
        <div class="panel-tabs" role="tablist">
            @foreach ($tabs as $key => $label)
                <button type="button"
                        role="tab"
                        aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                        @class(['panel-tab', 'panel-tab--active' => $tab === $key])
                        wire:click="setTab('{{ $key }}')">
                    {{ $label }}
                </button>
            @endforeach
        </div>

        @if (! $supported)
            <div class="panel-notice panel-notice--warning">
                <p class="panel-notice-title">Read-only database access is not configured</p>
                <p>
                    Add <code>DB_READONLY_USERNAME</code> and
                    <code>DB_READONLY_PASSWORD</code> to .env on the server
                    (a MySQL user with SELECT, SHOW VIEW and PROCESS). Until then the panel cannot inspect MySQL.
                </p>
            </div>
        @elseif ($tab === 'health')
            <div class="panel-grid-2">
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <h3 class="panel-title">Server</h3>
                    <p class="panel-subtle">Read-only, from SHOW GLOBAL STATUS. The panel never writes to MySQL.</p>

                    <div class="panel-list">
                        @foreach ($inspector->status() as $name => $value)
                            <div class="panel-list-row">
                                <span class="panel-subtle">{{ $name }}</span>
                                <span class="panel-mono">{{ $value }}</span>
                            </div>
                        @endforeach
                    </div>
                </section>

                <section class="panel-card panel-card--padded panel-stack--tight">
                    <h3 class="panel-title">Top tables by size</h3>

                    @php($tables = $inspector->topTables())

                    @if ($tables === [])
                        <p class="panel-subtle">No tables found.</p>
                    @else
                        <div class="panel-list">
                            @foreach ($tables as $table)
                                <div class="panel-list-row">
                                    <span class="panel-mono panel-truncate">{{ $table['name'] }}</span>
                                    <span class="panel-value">{{ $size($table['bytes']) }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            </div>

            <section class="panel-card panel-card--padded panel-stack--tight">
                <h3 class="panel-title">Slow queries</h3>
                <p class="panel-subtle">
                    Requires <code>log_output</code> to include TABLE and SELECT on <code>mysql.slow_log</code>:
                    <code>SET GLOBAL log_output = 'TABLE'; SET GLOBAL slow_query_log = 'ON'; SET GLOBAL long_query_time = 1;</code>
                </p>

                @php($slowQueries = $inspector->slowQueries())

                @if ($slowQueries === [])
                    <p class="panel-subtle">No slow query entries are readable.</p>
                @else
                    <div class="panel-list">
                        @foreach ($slowQueries as $query)
                            <div class="panel-list-row">
                                <span class="panel-mono panel-truncate" title="{{ $query['sql_text'] }}">
                                    {{ $query['start_time'] }} · {{ $query['user_host'] }}
                                </span>
                                <span class="panel-value">{{ number_format($query['query_time'], 2) }}s</span>
                                <button type="button"
                                        wire:click="explainSlowQuery({{ $loop->index }})"
                                        wire:loading.attr="disabled"
                                        class="btn btn-secondary btn--small">
                                    Explain
                                </button>
                            </div>
                        @endforeach
                    </div>
                @endif

                @if ($explainSql !== null)
                    <div class="panel-stack--tight" style="margin-top:12px">
                        <div class="panel-row panel-row--between">
                            <p class="panel-label">EXPLAIN</p>
                            <button type="button" wire:click="closeExplain" class="btn btn-secondary btn--small">Close</button>
                        </div>
                        <pre class="panel-code-block panel-code-block--wrap">{{ $explainSql }}</pre>
                        @if ($explainError)
                            <div class="panel-notice panel-notice--warning">
                                <p class="panel-notice-title">Could not explain this statement</p>
                                <p>{{ $explainError }}</p>
                            </div>
                        @elseif ($explainRows !== [])
                            @php($explainColumns = array_keys($explainRows[0]))
                            <div class="panel-table-wrap">
                                <table class="panel-table">
                                    <thead>
                                        <tr>
                                            @foreach ($explainColumns as $column)
                                                <th>{{ $column }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($explainRows as $row)
                                            <tr>
                                                @foreach ($explainColumns as $column)
                                                    <td class="panel-truncate" title="{{ is_scalar($row[$column] ?? null) ? $row[$column] : '' }}">
                                                        {{ is_scalar($row[$column] ?? null) ? $row[$column] : '—' }}
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                @endif
            </section>

            <section class="panel-card panel-card--padded panel-stack--tight" wire:poll.30s>
                <h3 class="panel-title">Processes</h3>
                <p class="panel-subtle">Current sessions from SHOW FULL PROCESSLIST, longest first.</p>

                @php($processes = array_slice($inspector->processList(), 0, 15))

                @if ($processes === [])
                    <p class="panel-subtle">The process list is empty, or the read-only user cannot see other sessions.</p>
                @else
                    <div class="panel-table-wrap">
                        <table class="panel-table">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>User</th>
                                    <th>Database</th>
                                    <th>Command</th>
                                    <th>Time</th>
                                    <th>State</th>
                                    <th>Query</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($processes as $process)
                                    <tr>
                                        <td>{{ $process['id'] }}</td>
                                        <td>{{ $process['user'] }}</td>
                                        <td>{{ $process['db'] ?? '—' }}</td>
                                        <td>{{ $process['command'] }}</td>
                                        <td>{{ $process['time'] }}s</td>
                                        <td>{{ \Illuminate\Support\Str::limit((string) $process['state'], 30) }}</td>
                                        <td>{{ \Illuminate\Support\Str::limit((string) $process['info'], 80) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @else
            <div class="panel-card panel-card--clip">
                {{ $this->table }}
            </div>
        @endif
    </div>
</x-filament-panels::page>
