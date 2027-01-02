<x-filament-panels::page>
    <div class="panel-stack">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Import / migrate</h2>
                <p class="panel-subtle">Import domains from CSV, DNS zones from line-based zone text, or domains and DNS zones from an ISPConfig SQL dump. Imported domains stay inactive until you review them.</p>
            </div>
        </div>

        @if ($error)
            <div class="panel-notice panel-notice--danger">
                <p class="panel-notice-title">Import error</p>
                <p>{{ $error }}</p>
            </div>
        @endif

        @if ($resultSummary)
            <div class="panel-notice panel-notice--success">
                <p class="panel-notice-title">{{ $resultTitle }}</p>
                <p>{{ $resultSummary }}</p>
                @if ($resultErrors !== [])
                    <ul class="panel-notice-list">
                        @foreach ($resultErrors as $item)
                            <li>{{ $item }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif

        <div class="panel-grid-2">
            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h3 class="panel-title">Domains from CSV</h3>
                    <p class="panel-subtle">One row per line: <code>domain,type,document_root,php_version,active</code>. Types: laravel, php, static, proxy. Example: <code>example.com,php,/var/www/example.com,8.4,0</code></p>
                </div>
                <form wire:submit="importCsv" class="panel-stack--tight">
                    <label class="panel-field">
                        <span class="panel-label">CSV</span>
                        <textarea wire:model="csvText" rows="6" class="panel-input panel-mono" placeholder="domain,type,document_root,php_version,active"></textarea>
                        @error('csvText') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Import domains</button>
                    </div>
                </form>
            </section>

            <section class="panel-card panel-card--padded panel-stack--tight">
                <div>
                    <h3 class="panel-title">DNS zone text</h3>
                    <p class="panel-subtle">Line format: <code>name TYPE ttl content</code> (for example <code>www A 3600 203.0.113.10</code>). The zone is created in PowerDNS if missing.</p>
                </div>
                <form wire:submit="importZone" class="panel-stack--tight">
                    <label class="panel-field">
                        <span class="panel-label">Domain / zone</span>
                        <input type="text" wire:model="zoneDomain" class="panel-input" placeholder="example.com">
                        @error('zoneDomain') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <label class="panel-field">
                        <span class="panel-label">Zone records</span>
                        <textarea wire:model="zoneText" rows="5" class="panel-input panel-mono" placeholder="www A 3600 203.0.113.10"></textarea>
                        @error('zoneText') <span class="panel-text-danger">{{ $message }}</span> @enderror
                    </label>
                    <div class="panel-actions">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Import DNS zone</button>
                    </div>
                </form>
            </section>
        </div>

        <section class="panel-card panel-card--padded panel-stack--tight">
            <div>
                <h3 class="panel-title">ISPConfig SQL dump</h3>
                <p class="panel-subtle">Upload a mysqldump of the ISPConfig database. The importer reads <code>web_domain</code>, <code>dns_soa</code> and <code>dns_rr</code> rows, creates the domains inactive and imports DNS records into PowerDNS.</p>
            </div>
            <form wire:submit="importSql" class="panel-form-grid">
                <label class="panel-field panel-field--wide">
                    <span class="panel-label">SQL dump file (.sql)</span>
                    <input type="file" wire:model="sqlFile" accept=".sql,.txt" class="panel-input">
                    @error('sqlFile') <span class="panel-text-danger">{{ $message }}</span> @enderror
                </label>
                <div class="panel-actions">
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Import ISPConfig dump</button>
                </div>
            </form>
        </section>
    </div>
</x-filament-panels::page>
