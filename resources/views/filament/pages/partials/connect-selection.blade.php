@php
    $sourceDatabases = $sourceDatabases ?? $this->sourceDatabases();
    $sourceFolders = $sourceFolders ?? $this->sourceFolders();
@endphp

<div class="connect-selector" x-data="{ dbQuery: '', folderQuery: '' }">
    <div class="connect-selector-head">
        <div>
            <h3 class="panel-title">Choose what Server 1 shares</h3>
            <p class="panel-subtle">
                {{ count($this->selectedDatabases) }} database(s) and {{ count($this->selectedFolders) }} folder(s) selected.
                Both servers must approve the same selection.
            </p>
        </div>
        <div class="panel-actions">
            <button type="button" class="btn btn-secondary btn--small" wire:click="selectAllDatabases" wire:loading.attr="disabled">
                All databases
            </button>
            <button type="button" class="btn btn-secondary btn--small" wire:click="selectAllFolders" wire:loading.attr="disabled">
                All folders
            </button>
        </div>
    </div>

    <div class="connect-picker-grid">
        <div class="connect-picker">
            <div class="connect-picker-head">
                <h4 class="panel-label">Databases ({{ count($sourceDatabases) }})</h4>
                @if ($sourceDatabases !== [])
                    <input type="search"
                           class="panel-input connect-picker-search"
                           placeholder="Search databases…"
                           aria-label="Search databases"
                           x-model="dbQuery">
                @endif
            </div>

            @if ($sourceDatabases === [])
                <p class="panel-subtle">No shareable databases found on Server 1 (system and panel databases are excluded).</p>
            @else
                <div class="connect-picker-list">
                    @foreach ($sourceDatabases as $database)
                        <label class="panel-checkbox connect-picker-item"
                               data-name="{{ strtolower($database) }}"
                               x-show="dbQuery === '' || $el.dataset.name.includes(dbQuery.trim().toLowerCase())"
                               wire:key="connect-db-{{ $database }}">
                            <input type="checkbox" wire:model="selectedDatabases" value="{{ $database }}">
                            <span class="panel-mono">{{ $database }}</span>
                        </label>
                    @endforeach
                </div>
                <div class="panel-actions" style="margin-top: 8px;">
                    <button type="button" class="btn btn-secondary btn--small" wire:click="clearDatabases" wire:loading.attr="disabled">
                        Clear databases
                    </button>
                </div>
            @endif
        </div>

        <div class="connect-picker">
            <div class="connect-picker-head">
                <h4 class="panel-label">Folders ({{ count($sourceFolders) }})</h4>
                @if ($sourceFolders !== [])
                    <input type="search"
                           class="panel-input connect-picker-search"
                           placeholder="Search folders…"
                           aria-label="Search folders"
                           x-model="folderQuery">
                @endif
            </div>

            @if ($sourceFolders === [])
                <p class="panel-subtle">No site folders found on Server 1.</p>
            @else
                <div class="connect-picker-list">
                    @foreach ($sourceFolders as $folder)
                        <label class="panel-checkbox connect-picker-item"
                               data-name="{{ strtolower($folder) }}"
                               x-show="folderQuery === '' || $el.dataset.name.includes(folderQuery.trim().toLowerCase())"
                               wire:key="connect-folder-{{ md5($folder) }}">
                            <input type="checkbox" wire:model="selectedFolders" value="{{ $folder }}">
                            <span class="panel-mono">{{ $folder }}</span>
                        </label>
                    @endforeach
                </div>
                <div class="panel-actions" style="margin-top: 8px;">
                    <button type="button" class="btn btn-secondary btn--small" wire:click="clearFolders" wire:loading.attr="disabled">
                        Clear folders
                    </button>
                </div>
            @endif
        </div>
    </div>

    <details class="connect-advanced">
        <summary>Advanced options (.env / config)</summary>
        <div class="connect-advanced-body">
            <label class="panel-checkbox">
                <input type="checkbox" wire:model="shareEnv">
                Share application .env / config (contains APP_KEY and database passwords)
            </label>
            <p class="panel-subtle">
                Off by default. Leave this off unless both servers should carry identical secrets.
                .env files are excluded from Syncthing while this option is off.
            </p>
        </div>
    </details>
</div>
