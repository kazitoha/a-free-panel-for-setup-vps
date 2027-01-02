<x-filament-panels::page>
    {{-- CodeMirror is only needed here, so it is not part of the global admin bundle. --}}
    @vite('resources/js/file-editor.js')

    @php
        $crumbs = $this->breadcrumbs();
        $zipEnabled = class_exists(\ZipArchive::class);
        $selectedCount = count($selected);
        $trashCount = count($trashItems);
        $uploadMaxKb = app(\App\Services\Files\UploadSettings::class)->maxKilobytes();
        $uploadMaxMb = (int) floor($uploadMaxKb / 1024);
        $currentFolder = $path === '' ? basename($root) ?: $root : basename($path);
        $allSelected = $this->allSelected();
        $selectableCount = count(array_filter($entries, fn (array $entry): bool => ! $entry['protected']));
        $directoryCount = count(array_filter($entries, fn (array $entry): bool => $entry['is_directory']));
        $fileCount = count($entries) - $directoryCount;
        $sortIcon = fn (string $column): string => $sortBy !== $column
            ? 'heroicon-o-chevron-up-down'
            : ($sortDirection === 'asc' ? 'heroicon-o-chevron-up' : 'heroicon-o-chevron-down');
    @endphp

    <div class="panel-stack">
        @if ($roots === [])
            <div class="panel-notice panel-notice--warning" role="status">
                <h2 class="panel-notice-title">No file manager roots available</h2>
                <p>
                    Add one or more existing absolute directories to <code>FILE_MANAGER_ROOTS</code>
                    in the server's <code>.env</code> and run <code>php artisan config:clear</code>.
                </p>
            </div>
        @else
            <div class="panel-page-intro">
                <div class="panel-page-intro-text">
                    <h2 class="panel-title">File manager</h2>
                    <p class="panel-subtle">
                        {{ $root }}@if ($path !== '')/{{ $path }}@endif ·
                        {{ count($entries) }} {{ \Illuminate\Support\Str::plural('item', count($entries)) }} ·
                        {{ $this->directorySize() }}
                    </p>
                </div>
            </div>

            {{-- Explorer ------------------------------------------------------- --}}
            <section class="panel-card fm-explorer" x-data="{ query: '' }">
                {{-- Folder tabs ---------------------------------------------- --}}
                <div class="fm-tabs" role="tablist" aria-label="Open folders">
                    @foreach ($openTabs as $tabIndex => $tabPath)
                        @php($tabActive = $tabPath === $path)
                        @php($tabLabel = $tabPath === '' ? (basename($root) ?: $root) : basename($tabPath))
                        <div wire:key="fm-tab-{{ md5($tabPath) }}"
                             class="fm-tab {{ $tabActive ? 'fm-tab--active' : '' }}"
                             role="presentation">
                            <button type="button"
                                    wire:click="openTab(@js($tabPath))"
                                    class="fm-tab-label"
                                    role="tab"
                                    aria-selected="{{ $tabActive ? 'true' : 'false' }}"
                                    title="{{ $tabPath === '' ? $root : $root.'/'.$tabPath }}">
                                <x-filament::icon icon="heroicon-o-folder" class="fm-tab-icon" />
                                <span>{{ $tabLabel }}</span>
                            </button>
                            <button type="button"
                                    wire:click="closeTab({{ $tabIndex }})"
                                    class="fm-tab-close"
                                    title="Close tab"
                                    aria-label="Close {{ $tabLabel }} tab">
                                <x-filament::icon icon="heroicon-o-x-mark" class="fm-tab-close-icon" />
                            </button>
                        </div>
                    @endforeach

                    <button type="button"
                            wire:click="newTab"
                            class="fm-tab-add"
                            title="Open the root folder in a new tab"
                            aria-label="New tab">
                        <x-filament::icon icon="heroicon-o-plus" class="fm-tab-close-icon" />
                    </button>
                </div>

                {{-- Path bar ------------------------------------------------- --}}
                <div class="fm-pathbar" aria-label="Current directory">
                    <div class="fm-pathbar-nav">
                        <button type="button"
                                wire:click="goUp"
                                class="fm-icon-btn"
                                title="Parent directory"
                                aria-label="Parent directory"
                                @disabled($path === '')>
                            <x-filament::icon icon="heroicon-o-arrow-left" class="fm-btn-icon" />
                        </button>

                        <nav class="fm-breadcrumbs" aria-label="Breadcrumb">
                            <button type="button" wire:click="openDirectory('')" class="fm-crumb fm-crumb--root" title="{{ $root }}">
                                <x-filament::icon icon="heroicon-o-home" class="fm-crumb-icon" />
                                <span>{{ basename($root) ?: $root }}</span>
                            </button>

                            @foreach ($crumbs as $index => $crumb)
                                <x-filament::icon icon="heroicon-o-chevron-right" class="fm-crumb-sep" aria-hidden="true" />

                                @if ($loop->last)
                                    <span class="fm-crumb-current" title="{{ $path }}">{{ $crumb }}</span>
                                @else
                                    <button type="button"
                                            wire:click="openBreadcrumb({{ $index }})"
                                            class="fm-crumb"
                                            title="{{ $this->pathForBreadcrumb($index) }}">
                                        {{ $crumb }}
                                    </button>
                                @endif
                            @endforeach
                        </nav>
                    </div>

                    <div class="fm-pathbar-tools">
                        <label class="fm-switch" title="Show hidden files">
                            <input type="checkbox" wire:model.live="showHidden" class="fm-switch-input">
                            <span class="fm-switch-track" aria-hidden="true"><span class="fm-switch-thumb"></span></span>
                            <span class="fm-switch-label">Hidden</span>
                        </label>

                        <select wire:model.live="root" class="fm-select" aria-label="Root directory" title="{{ $root }}">
                            @foreach ($roots as $rootPath)
                                <option value="{{ $rootPath }}">{{ $rootPath }}</option>
                            @endforeach
                        </select>

                        <button type="button"
                                wire:click="reload"
                                class="fm-icon-btn"
                                title="Refresh listing"
                                aria-label="Refresh listing">
                            <x-filament::icon icon="heroicon-o-arrow-path" class="fm-btn-icon" />
                        </button>
                    </div>
                </div>

                {{-- Toolbar -------------------------------------------------- --}}
                <div class="fm-toolbar">
                    <div class="fm-toolbar-left">
                        <button type="button" wire:click="toggleUpload" class="fm-tool-btn fm-tool-btn--primary">
                            <x-filament::icon icon="heroicon-o-arrow-up-tray" class="fm-tool-icon" />
                            <span>Upload</span>
                        </button>

                        <div class="fm-menu-wrap"
                             x-data="{ open: false }"
                             x-on:click.outside="open = false"
                             x-on:keydown.escape.window="open = false">
                            <button type="button"
                                    class="fm-tool-btn"
                                    x-on:click="open = !open"
                                    x-bind:aria-expanded="open"
                                    aria-haspopup="menu">
                                <x-filament::icon icon="heroicon-o-folder-plus" class="fm-tool-icon" />
                                <span>New</span>
                                <x-filament::icon icon="heroicon-o-chevron-down" class="fm-caret" />
                            </button>

                            <div class="fm-menu" x-show="open" x-cloak role="menu">
                                <button type="button"
                                        class="fm-menu-item"
                                        role="menuitem"
                                        wire:click="beginCreate('file')"
                                        x-on:click="open = false">
                                    <x-filament::icon icon="heroicon-o-document-plus" class="fm-menu-item-icon" />
                                    New file
                                </button>
                                <button type="button"
                                        class="fm-menu-item"
                                        role="menuitem"
                                        wire:click="beginCreate('folder')"
                                        x-on:click="open = false">
                                    <x-filament::icon icon="heroicon-o-folder-plus" class="fm-menu-item-icon" />
                                    New folder
                                </button>
                            </div>
                        </div>

                        <div class="fm-menu-wrap"
                             x-data="{ open: false }"
                             x-on:click.outside="open = false"
                             x-on:keydown.escape.window="open = false">
                            <button type="button"
                                    class="fm-tool-btn"
                                    x-on:click="open = !open"
                                    x-bind:aria-expanded="open"
                                    aria-haspopup="menu">
                                <x-filament::icon icon="heroicon-o-adjustments-horizontal" class="fm-tool-icon" />
                                <span>Operations</span>
                                <x-filament::icon icon="heroicon-o-chevron-down" class="fm-caret" />
                            </button>

                            <div class="fm-menu" x-show="open" x-cloak role="menu">
                                <button type="button"
                                        class="fm-menu-item"
                                        role="menuitem"
                                        wire:click="openCurrentDirectoryTerminal"
                                        x-on:click="open = false">
                                    <x-filament::icon icon="heroicon-o-command-line" class="fm-menu-item-icon" />
                                    Open terminal here
                                </button>
                                <button type="button"
                                        class="fm-menu-item"
                                        role="menuitem"
                                        wire:click="openPermissionCurrent"
                                        x-on:click="open = false">
                                    <x-filament::icon icon="heroicon-o-key" class="fm-menu-item-icon" />
                                    Permissions
                                </button>
                                <button type="button"
                                        class="fm-menu-item"
                                        role="menuitem"
                                        wire:click="selectAll"
                                        x-on:click="open = false"
                                        @disabled($selectableCount === 0)>
                                    <x-filament::icon icon="heroicon-o-check" class="fm-menu-item-icon" />
                                    Select all
                                </button>
                            </div>
                        </div>

                        <button type="button"
                                wire:click="toggleTrash"
                                class="fm-tool-btn {{ $trashOpen ? 'fm-tool-btn--active' : '' }}"
                                title="Open trash">
                            <x-filament::icon icon="heroicon-o-trash" class="fm-tool-icon" />
                            <span>Trash</span>
                            @if ($trashCount > 0)
                                <span class="fm-badge-count">{{ $trashCount }}</span>
                            @endif
                        </button>
                    </div>

                    <div class="fm-toolbar-right">
                        <label class="fm-search">
                            <x-filament::icon icon="heroicon-o-magnifying-glass" class="fm-search-icon" />
                            <input type="search"
                                   x-model="query"
                                   x-ref="searchInput"
                                   class="fm-search-input"
                                   placeholder="Search in this folder…"
                                   aria-label="Search in this folder"
                                   autocomplete="off">
                            <button type="button"
                                    class="fm-search-clear"
                                    x-show="query !== ''"
                                    x-cloak
                                    x-on:click="query = ''; $refs.searchInput?.focus()"
                                    aria-label="Clear search">
                                <x-filament::icon icon="heroicon-o-x-mark" class="fm-search-clear-icon" />
                            </button>
                        </label>
                    </div>
                </div>

                {{-- New file / folder bar ------------------------------------ --}}
                @if ($creating !== null)
                    <form class="fm-inline-panel"
                          wire:submit.prevent="{{ $creating === 'file' ? 'createFile' : 'createFolder' }}">
                        <span class="fm-inline-icon">
                            <x-filament::icon
                                :icon="$creating === 'file' ? 'heroicon-o-document-plus' : 'heroicon-o-folder-plus'"
                                class="fm-tool-icon" />
                        </span>

                        <div class="fm-grow">
                            <p class="fm-inline-title">
                                {{ $creating === 'file' ? 'Create a new file' : 'Create a new folder' }}
                                <span class="panel-mono">/{{ $path === '' ? '' : $path.'/' }}</span>
                            </p>

                            <div class="fm-create-row">
                                <input type="text"
                                       class="panel-input fm-create-input"
                                       wire:model="newName"
                                       x-ref="createInput"
                                       x-init="$nextTick(() => $refs.createInput?.focus())"
                                       placeholder="{{ $creating === 'file' ? 'e.g. index.php' : 'e.g. assets' }}"
                                       autocomplete="off"
                                       aria-label="{{ $creating === 'file' ? 'New file name' : 'New folder name' }}">

                                <button type="submit" wire:loading.attr="disabled" class="btn btn-primary btn--small">
                                    {{ $creating === 'file' ? 'Create file' : 'Create folder' }}
                                </button>
                                <button type="button" wire:click="cancelCreate" class="btn btn-secondary btn--small">
                                    Cancel
                                </button>
                            </div>

                            @error('newName')
                                <p class="panel-text-danger">{{ $message }}</p>
                            @enderror
                        </div>
                    </form>
                @endif

                {{-- Selection bar -------------------------------------------- --}}
                @if ($selectedCount > 0)
                    <div class="fm-selection-bar">
                        <span class="fm-selection-count">
                            <x-filament::icon icon="heroicon-o-check-circle" class="fm-tool-icon" />
                            {{ $selectedCount }} selected
                        </span>

                        <div class="fm-selection-actions">
                            <button type="button"
                                    wire:click="bulkZip"
                                    wire:loading.attr="disabled"
                                    class="btn btn-secondary btn--small">
                                Zip selected
                            </button>
                            <button type="button" wire:click="beginTransfer('copy')" class="btn btn-secondary btn--small">
                                Copy to…
                            </button>
                            <button type="button" wire:click="beginTransfer('move')" class="btn btn-secondary btn--small">
                                Move to…
                            </button>
                            <button type="button"
                                    wire:click="bulkTrash"
                                    wire:confirm="Move {{ $selectedCount }} selected item(s) to the trash?"
                                    wire:loading.attr="disabled"
                                    class="btn btn-danger btn--small">
                                Delete
                            </button>
                            <button type="button" wire:click="clearSelection" class="btn btn-secondary btn--small">
                                Clear
                            </button>
                        </div>
                    </div>
                @endif

                {{-- Transfer destination picker ------------------------------ --}}
                @if ($transferAction !== null)
                    <div class="fm-transfer-wrap">
                        <div class="fm-transfer">
                            <div class="fm-transfer-head">
                                <div class="fm-grow">
                                    <p class="fm-transfer-title">
                                        {{ $transferAction === 'move' ? 'Move' : 'Copy' }}
                                        {{ $selectedCount }} {{ \Illuminate\Support\Str::plural('item', $selectedCount) }} into
                                        <span class="panel-mono">{{ $destinationPath === '' ? '/' : $destinationPath.'/' }}</span>
                                    </p>
                                    <p class="panel-subtle">Choose a folder, or confirm to use this location.</p>
                                </div>

                                <div class="panel-actions">
                                    <button type="button"
                                            wire:click="confirmTransfer"
                                            wire:loading.attr="disabled"
                                            class="btn btn-primary btn--small">
                                        {{ $transferAction === 'move' ? 'Move here' : 'Copy here' }}
                                    </button>
                                    <button type="button" wire:click="cancelTransfer" class="btn btn-secondary btn--small">
                                        Cancel
                                    </button>
                                </div>
                            </div>

                            <div class="fm-actions">
                                @if ($destinationPath !== '')
                                    <button type="button" wire:click="destinationUp" class="fm-chip fm-chip--button">
                                        <x-filament::icon icon="heroicon-o-arrow-left" class="fm-chip-icon" />
                                        Up
                                    </button>
                                @endif

                                @forelse ($destinationFolders as $folder)
                                    <button type="button"
                                            wire:click="browseDestination(@js($folder['path']))"
                                            class="fm-chip fm-chip--button">
                                        <x-filament::icon icon="heroicon-o-folder" class="fm-chip-icon" />
                                        {{ $folder['name'] }}
                                    </button>
                                @empty
                                    <span class="panel-subtle">No subfolders here — use this folder or go up.</span>
                                @endforelse
                            </div>
                        </div>
                    </div>
                @endif

                {{-- Listing -------------------------------------------------- --}}
                <div class="panel-table-wrap fm-table-wrap">
                    <table class="panel-table fm-table">
                        <thead>
                            <tr>
                                <th class="fm-check-col">
                                    <input type="checkbox"
                                           class="fm-checkbox"
                                           wire:click="toggleSelectAll"
                                           @checked($allSelected)
                                           @disabled($selectableCount === 0)
                                           aria-label="Select all items">
                                </th>
                                <th>
                                    <button type="button"
                                            wire:click="sort('name')"
                                            class="fm-sort-btn {{ $sortBy === 'name' ? 'fm-sort-btn--active' : '' }}"
                                            title="Sort by name">
                                        Name
                                        <x-filament::icon :icon="$sortIcon('name')" class="fm-sort-icon" />
                                    </button>
                                </th>
                                <th class="fm-col-size">
                                    <button type="button"
                                            wire:click="sort('size')"
                                            class="fm-sort-btn {{ $sortBy === 'size' ? 'fm-sort-btn--active' : '' }}"
                                            title="Sort by size">
                                        Size
                                        <x-filament::icon :icon="$sortIcon('size')" class="fm-sort-icon" />
                                    </button>
                                </th>
                                <th class="fm-col-perms">Permissions</th>
                                <th class="fm-col-owner">
                                    <button type="button"
                                            wire:click="sort('owner')"
                                            class="fm-sort-btn {{ $sortBy === 'owner' ? 'fm-sort-btn--active' : '' }}"
                                            title="Sort by owner">
                                        Owner
                                        <x-filament::icon :icon="$sortIcon('owner')" class="fm-sort-icon" />
                                    </button>
                                </th>
                                <th class="fm-col-modified">
                                    <button type="button"
                                            wire:click="sort('modified')"
                                            class="fm-sort-btn {{ $sortBy === 'modified' ? 'fm-sort-btn--active' : '' }}"
                                            title="Sort by modified time">
                                        Modified
                                        <x-filament::icon :icon="$sortIcon('modified')" class="fm-sort-icon" />
                                    </button>
                                </th>
                                <th class="fm-actions-col"><span class="fm-sr-only">Operations</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @if ($path !== '')
                                <tr class="fm-parent-row">
                                    <td colspan="7">
                                        <div class="fm-parent-row-inner">
                                            <button type="button" wire:click="goUp" class="fm-parent-link">
                                                <x-filament::icon icon="heroicon-o-arrow-uturn-left" class="fm-tool-icon" />
                                                Parent directory
                                            </button>
                                            <button type="button"
                                                    wire:click="zipCurrent"
                                                    wire:loading.attr="disabled"
                                                    class="fm-parent-action">
                                                <x-filament::icon icon="heroicon-o-archive-box-arrow-down" class="fm-tool-icon" />
                                                Download this folder as .zip
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endif

                            @forelse ($entries as $entry)
                                @php($visual = $this->entryVisual($entry))
                                @php($selectedRow = in_array($entry['path'], $selected, true))
                                @php($canOpen = $entry['is_directory'] || ($entry['editable'] && ! $entry['protected']))
                                <tr wire:key="fm-{{ md5($entry['path']) }}"
                                    class="fm-row {{ $selectedRow ? 'fm-row-selected' : '' }}"
                                    data-name="{{ strtolower($entry['name']) }}"
                                    x-show="query === '' || $el.dataset.name.includes(query.trim().toLowerCase())"
                                    @if ($canOpen)
                                        x-on:dblclick="if (! $event.target.closest('button, input, a, label')) $wire.openEntry({{ $loop->index }})"
                                    @endif>
                                    <td class="fm-check-col">
                                        @if ($entry['protected'])
                                            <span class="fm-lock" title="Protected by the panel">
                                                <x-filament::icon icon="heroicon-o-lock-closed" class="fm-lock-icon" />
                                            </span>
                                        @else
                                            <input type="checkbox"
                                                   class="fm-checkbox"
                                                   value="{{ $entry['path'] }}"
                                                   wire:model.live="selected"
                                                   aria-label="Select {{ $entry['name'] }}">
                                        @endif
                                    </td>

                                    <td class="fm-name-cell">
                                        <div class="fm-name-wrap">
                                            <span class="fm-file-icon fm-file-icon--{{ $visual['tone'] }}">
                                                <x-filament::icon :icon="$visual['icon']" class="fm-file-svg" />
                                            </span>

                                            @if ($renamingPath === $entry['path'])
                                                <input type="text"
                                                       class="fm-inline-input"
                                                       wire:model="renameValue"
                                                       wire:keydown.enter="renameItem"
                                                       x-ref="renameInput"
                                                       x-init="$nextTick(() => $refs.renameInput?.focus())"
                                                       aria-label="New name for {{ $entry['name'] }}">
                                            @else
                                                <div class="fm-name">
                                                    @if ($entry['is_directory'])
                                                        <button type="button"
                                                                wire:click="openEntry({{ $loop->index }})"
                                                                class="fm-link"
                                                                title="{{ $entry['path'] }}">
                                                            {{ $entry['name'] }}
                                                        </button>
                                                    @elseif ($entry['editable'] && ! $entry['protected'])
                                                        <button type="button"
                                                                wire:click="openEntry({{ $loop->index }})"
                                                                class="fm-link"
                                                                title="{{ $entry['path'] }}">
                                                            {{ $entry['name'] }}
                                                        </button>
                                                    @else
                                                        <span class="fm-name-text" title="{{ $entry['path'] }}">{{ $entry['name'] }}</span>
                                                    @endif

                                                    @if ($entry['is_link'])
                                                        <span class="fm-tag fm-tag--warn" title="Symlink to {{ $entry['link_target'] ?? 'an unknown target' }} — links outside this folder are blocked">
                                                            symlink → {{ \Illuminate\Support\Str::limit($entry['link_target'] ?? '?', 40) }}
                                                        </span>
                                                    @endif

                                                    @if ($entry['protected'])
                                                        <span class="fm-badge">protected</span>
                                                    @endif
                                                </div>
                                            @endif
                                        </div>
                                    </td>

                                    <td class="fm-col-size fm-nowrap">
                                        @if ($entry['is_directory'])
                                            @if (array_key_exists($entry['path'], $calculatedSizes))
                                                <span class="fm-size-value">{{ \App\Services\Files\FileManager::humanSize($calculatedSizes[$entry['path']]) }}</span>
                                            @else
                                                <button type="button"
                                                        wire:click="calculateSize({{ $loop->index }})"
                                                        wire:loading.attr="disabled"
                                                        wire:target="calculateSize"
                                                        class="fm-calc-btn"
                                                        title="Click to calculate folder size">
                                                    Calculate
                                                </button>
                                            @endif
                                        @else
                                            {{ \App\Services\Files\FileManager::humanSize($entry['size']) }}
                                        @endif
                                    </td>

                                    <td class="fm-col-perms fm-nowrap">
                                        <span class="fm-perms">{{ $entry['permissions'] ?? '—' }}</span>
                                    </td>

                                    <td class="fm-col-owner fm-nowrap panel-subtle">{{ $entry['owner'] ?? '—' }}</td>

                                    <td class="fm-col-modified fm-nowrap panel-subtle">{{ $entry['modified_at'] }}</td>

                                    <td class="fm-actions-cell">
                                        @if ($renamingPath === $entry['path'])
                                            <div class="fm-row-actions">
                                                <button type="button" wire:click="renameItem" class="btn btn-primary btn--small">
                                                    Save
                                                </button>
                                                <button type="button" wire:click="cancelRename" class="btn btn-secondary btn--small">
                                                    Cancel
                                                </button>
                                            </div>
                                        @else
                                            <div class="fm-row-menu-wrap"
                                                 x-data="{
                                                     open: false,
                                                     top: 0,
                                                     left: 0,
                                                     toggle(button) {
                                                         if (this.open) {
                                                             this.open = false;
                                                             return;
                                                         }
                                                         const rect = button.getBoundingClientRect();
                                                         const width = 208;
                                                         const height = 336;
                                                         this.left = Math.max(8, Math.min(rect.right - width, window.innerWidth - width - 8));
                                                         this.top = rect.bottom + 6 + height > window.innerHeight
                                                             ? Math.max(8, rect.top - height - 6)
                                                             : rect.bottom + 6;
                                                         this.open = true;
                                                     }
                                                 }"
                                                 x-on:keydown.escape.window="open = false"
                                                 x-on:scroll.window="open = false"
                                                 x-on:resize.window="open = false">
                                                <button type="button"
                                                        class="fm-operate-btn"
                                                        x-on:click="toggle($el)"
                                                        x-bind:aria-expanded="open"
                                                        aria-haspopup="menu"
                                                        title="Operations for {{ $entry['name'] }}"
                                                        aria-label="Operations for {{ $entry['name'] }}">
                                                    <x-filament::icon icon="heroicon-o-ellipsis-horizontal" class="fm-operate-icon" />
                                                    <span class="fm-operate-label">Operate</span>
                                                </button>

                                                <div class="fm-menu fm-menu--row"
                                                     x-show="open"
                                                     x-cloak
                                                     x-on:click.outside="open = false"
                                                     x-bind:style="'top: ' + top + 'px; left: ' + left + 'px;'"
                                                     role="menu"
                                                     aria-label="Operations for {{ $entry['name'] }}">
                                                    @if ($entry['is_directory'] || ($entry['editable'] && ! $entry['protected']))
                                                        <button type="button"
                                                                class="fm-menu-item"
                                                                role="menuitem"
                                                                wire:click="openEntry({{ $loop->index }})"
                                                                x-on:click="open = false">
                                                            <x-filament::icon :icon="$entry['is_directory'] ? 'heroicon-o-folder-open' : 'heroicon-o-pencil-square'" class="fm-menu-item-icon" />
                                                            {{ $entry['is_directory'] ? 'Open folder' : 'Edit file' }}
                                                        </button>
                                                    @endif

                                                    @if (! $entry['is_directory'])
                                                        <button type="button"
                                                                class="fm-menu-item"
                                                                role="menuitem"
                                                                wire:click="downloadEntry({{ $loop->index }})"
                                                                x-on:click="open = false">
                                                            <x-filament::icon icon="heroicon-o-arrow-down-tray" class="fm-menu-item-icon" />
                                                            Download
                                                        </button>
                                                    @endif

                                                    <button type="button"
                                                            class="fm-menu-item"
                                                            role="menuitem"
                                                            wire:click="openTerminalEntry({{ $loop->index }})"
                                                            x-on:click="open = false">
                                                        <x-filament::icon icon="heroicon-o-command-line" class="fm-menu-item-icon" />
                                                        Terminal here
                                                    </button>

                                                    @if (! $entry['protected'])
                                                        <div class="fm-menu-sep" role="separator"></div>

                                                        <button type="button"
                                                                class="fm-menu-item"
                                                                role="menuitem"
                                                                wire:click="beginEntryTransfer({{ $loop->index }}, 'copy')"
                                                                x-on:click="open = false">
                                                            <x-filament::icon icon="heroicon-o-document-duplicate" class="fm-menu-item-icon" />
                                                            Copy to…
                                                        </button>

                                                        <button type="button"
                                                                class="fm-menu-item"
                                                                role="menuitem"
                                                                wire:click="beginEntryTransfer({{ $loop->index }}, 'move')"
                                                                x-on:click="open = false">
                                                            <x-filament::icon icon="heroicon-o-arrows-right-left" class="fm-menu-item-icon" />
                                                            Move to…
                                                        </button>

                                                        @if ($zipEnabled)
                                                            <button type="button"
                                                                    class="fm-menu-item"
                                                                    role="menuitem"
                                                                    wire:click="zipEntry({{ $loop->index }})"
                                                                    wire:loading.attr="disabled"
                                                                    x-on:click="open = false">
                                                                <x-filament::icon icon="heroicon-o-archive-box" class="fm-menu-item-icon" />
                                                                Download as .zip
                                                            </button>

                                                            @if (! $entry['is_directory'] && str_ends_with(strtolower($entry['name']), '.zip'))
                                                                <button type="button"
                                                                        class="fm-menu-item"
                                                                        role="menuitem"
                                                                        wire:click="extractEntry({{ $loop->index }})"
                                                                        wire:confirm="Extract {{ $entry['name'] }} into this folder?"
                                                                        wire:loading.attr="disabled"
                                                                        x-on:click="open = false">
                                                                    <x-filament::icon icon="heroicon-o-archive-box-arrow-down" class="fm-menu-item-icon" />
                                                                    Extract here
                                                                </button>
                                                            @endif
                                                        @endif

                                                        <div class="fm-menu-sep" role="separator"></div>

                                                        <button type="button"
                                                                class="fm-menu-item"
                                                                role="menuitem"
                                                                wire:click="openPermissionEntry({{ $loop->index }})"
                                                                x-on:click="open = false">
                                                            <x-filament::icon icon="heroicon-o-key" class="fm-menu-item-icon" />
                                                            Permissions &amp; ownership
                                                        </button>

                                                        <button type="button"
                                                                class="fm-menu-item"
                                                                role="menuitem"
                                                                wire:click="startRenameEntry({{ $loop->index }})"
                                                                x-on:click="open = false">
                                                            <x-filament::icon icon="heroicon-o-pencil" class="fm-menu-item-icon" />
                                                            Rename
                                                        </button>

                                                        <div class="fm-menu-sep" role="separator"></div>

                                                        <button type="button"
                                                                class="fm-menu-item fm-menu-item--danger"
                                                                role="menuitem"
                                                                wire:click="deleteEntry({{ $loop->index }})"
                                                                wire:confirm="Move {{ $entry['name'] }} to the trash? You can restore it later."
                                                                x-on:click="open = false">
                                                            <x-filament::icon icon="heroicon-o-trash" class="fm-menu-item-icon" />
                                                            Move to trash
                                                        </button>
                                                    @endif
                                                </div>
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7">
                                        <div class="fm-empty">
                                            <span class="fm-empty-icon">
                                                <x-filament::icon icon="heroicon-o-folder-open" class="fm-empty-svg" />
                                            </span>
                                            <p class="fm-empty-title">This folder is empty</p>
                                            <p class="panel-subtle">Create a file or folder, or upload files to get started.</p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{-- Status bar ----------------------------------------------- --}}
                <div class="fm-statusbar">
                    <div class="fm-statusbar-info">
                        <span>
                            Total {{ $directoryCount }} {{ \Illuminate\Support\Str::plural('directory', $directoryCount) }},
                            {{ $fileCount }} {{ \Illuminate\Support\Str::plural('file', $fileCount) }}
                        </span>
                        <span class="fm-statusbar-dot" aria-hidden="true">·</span>
                        <span>File size: {{ $this->directorySize() }}</span>
                        @if ($selectedCount > 0)
                            <span class="fm-statusbar-dot" aria-hidden="true">·</span>
                            <span class="fm-statusbar-selected">{{ $selectedCount }} selected</span>
                        @endif
                    </div>

                    <label class="panel-checkbox fm-status-option">
                        <input type="checkbox" wire:model="overwriteOnExtract">
                        Overwrite when extracting
                    </label>
                </div>
            </section>

            {{-- Upload dialog ------------------------------------------------- --}}
            <div class="fm-modal {{ $uploadOpen ? 'fm-modal--open' : '' }}" @if (! $uploadOpen) aria-hidden="true" @endif>
                <div class="fm-modal-backdrop" wire:click="toggleUpload"></div>

                <div class="fm-dialog fm-dialog--upload" role="dialog" aria-modal="true" aria-label="Upload files">
                    <header class="fm-dialog-head">
                        <div class="fm-grow">
                            <h2 class="fm-dialog-title">
                                <x-filament::icon icon="heroicon-o-arrow-up-tray" class="fm-tool-icon" />
                                Upload files
                            </h2>
                            <p class="fm-dialog-sub">Into {{ $root }}@if ($path !== '')/{{ $path }}@endif</p>
                        </div>

                        <button type="button" wire:click="toggleUpload" class="fm-icon-btn" title="Close" aria-label="Close upload dialog">
                            <x-filament::icon icon="heroicon-o-x-mark" class="fm-btn-icon" />
                        </button>
                    </header>

                    <div class="fm-dialog-body"
                         x-data="{
                             dragging: false,
                             uploading: false,
                             progress: 0,
                             maxKb: {{ $uploadMaxKb }},
                             sizeError: '',
                             checkSizes(event) {
                                 this.sizeError = '';
                                 const limit = this.maxKb * 1024;
                                 const tooBig = Array.from(event.target.files).filter((file) => file.size > limit);
                                 if (tooBig.length > 0) {
                                     this.sizeError = tooBig
                                         .map((file) => file.name + ' is ' + (file.size / 1048576).toFixed(1) + ' MB')
                                         .join(', ') + ' — the limit is {{ $uploadMaxMb }} MB per file.';
                                     event.target.value = '';
                                 }
                             }
                         }"
                         x-on:livewire-upload-start="uploading = true; progress = 0"
                         x-on:livewire-upload-progress="progress = $event.detail.progress"
                         x-on:livewire-upload-finish="progress = 100; uploading = false"
                         x-on:livewire-upload-error="uploading = false"
                         x-on:livewire-upload-cancel="uploading = false">
                        <label class="fm-dropzone"
                               :class="{ 'fm-dropzone--drag': dragging }"
                               x-on:dragover.prevent="dragging = true"
                               x-on:dragleave.prevent="dragging = false"
                               x-on:drop.prevent="dragging = false; const files = $event.dataTransfer?.files; if (files && files.length) { $refs.uploadInput.files = files; $refs.uploadInput.dispatchEvent(new Event('change', { bubbles: true })); }">
                            <x-filament::icon icon="heroicon-o-cloud-arrow-up" class="fm-dropzone-icon" />
                            <span class="fm-dropzone-title">Click to choose files or drop them here</span>
                            <span class="fm-dropzone-hint">Maximum {{ $uploadMaxMb }} MB per file</span>
                            <input x-ref="uploadInput"
                                   type="file"
                                   wire:model="uploads"
                                   multiple
                                   x-on:change="checkSizes($event)"
                                   class="fm-dropzone-input"
                                   aria-label="Files to upload">
                        </label>

                        <p class="panel-text-danger" x-show="sizeError" x-cloak x-text="sizeError"></p>

                        <div class="fm-upload-progress fm-upload-progress--bar"
                             x-show="uploading"
                             x-cloak
                             role="progressbar"
                             aria-label="Upload progress"
                             aria-valuemin="0"
                             aria-valuemax="100"
                             x-bind:aria-valuenow="progress">
                            <div class="fm-upload-progress-head">
                                <span class="fm-upload-progress-label">
                                    <span class="fm-spinner" aria-hidden="true"></span>
                                    Uploading…
                                </span>
                                <span class="fm-upload-progress-percent" x-text="progress + '%'">0%</span>
                            </div>
                            <div class="fm-upload-progress-track" aria-hidden="true">
                                <div class="fm-upload-progress-fill" x-bind:style="`width: ${progress}%`"></div>
                            </div>
                        </div>

                        <div wire:loading wire:target="uploads" x-show="! uploading" class="fm-upload-progress">
                            <span class="fm-spinner" aria-hidden="true"></span>
                            Uploading… <span class="panel-dim">(large files take a moment)</span>
                        </div>

                        @if ($uploads !== [])
                            <div class="fm-upload-list">
                                @foreach ($uploads as $upload)
                                    @if (is_object($upload))
                                        <span class="fm-chip">
                                            <x-filament::icon icon="heroicon-o-document" class="fm-chip-icon" />
                                            {{ $upload->getClientOriginalName() }}
                                            <span class="panel-dim">{{ \App\Services\Files\FileManager::humanSize($upload->getSize()) }}</span>
                                        </span>
                                    @endif
                                @endforeach
                            </div>
                        @endif

                        @error('uploads')
                            <p class="panel-text-danger">{{ $message }}</p>
                        @enderror
                        @error('uploads.*')
                            <p class="panel-text-danger">{{ $message }}</p>
                        @enderror

                        <div class="fm-dialog-foot fm-dialog-foot--flat">
                            <button type="button" wire:click="toggleUpload" class="btn btn-secondary">
                                Cancel
                            </button>
                            <button type="button"
                                    wire:click="uploadFiles"
                                    wire:loading.attr="disabled"
                                    wire:target="uploads,uploadFiles"
                                    x-bind:disabled="uploading"
                                    class="btn btn-primary">
                                Upload files
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Permissions dialog -------------------------------------------- --}}
            @if ($permissionOpen)
                <div class="fm-modal fm-modal--open"
                     x-data
                     x-on:keydown.escape.window="$wire.closePermissions()">
                    <div class="fm-modal-backdrop" wire:click="closePermissions"></div>

                    <div class="fm-dialog fm-dialog--permissions" role="dialog" aria-modal="true" aria-label="Permissions">
                        <header class="fm-dialog-head">
                            <div class="fm-grow">
                                <h2 class="fm-dialog-title">
                                    <x-filament::icon icon="heroicon-o-key" class="fm-tool-icon" />
                                    Permissions &amp; ownership
                                </h2>
                                <p class="fm-dialog-sub panel-mono">{{ $permissionLabel === 'Root folder' ? $this->root : $permissionLabel }}</p>
                            </div>
                            <button type="button" wire:click="closePermissions" class="fm-icon-btn" title="Close" aria-label="Close permissions dialog">
                                <x-filament::icon icon="heroicon-o-x-mark" class="fm-btn-icon" />
                            </button>
                        </header>

                        <form class="fm-dialog-body panel-stack panel-stack--tight" wire:submit.prevent="submitPermissionChange">
                            <p class="panel-subtle">
                                Changes are queued and applied as root by the restricted <span class="panel-mono">panel-files</span> helper within a minute.
                                Leave a field blank to keep the current value.
                            </p>

                            <div class="panel-grid-2">
                                <label class="panel-field">
                                    <span class="panel-label">Mode</span>
                                    <input type="text" class="panel-input panel-mono" wire:model="permissionMode" placeholder="0755 or 644" maxlength="4" autocomplete="off">
                                </label>
                                <label class="panel-checkbox" style="align-self:end;">
                                    <input type="checkbox" wire:model="permissionRecursive">
                                    Recursive (also change contents)
                                </label>
                            </div>

                            <div class="panel-grid-2">
                                <label class="panel-field">
                                    <span class="panel-label">Owner (user)</span>
                                    <input type="text" class="panel-input panel-mono" wire:model="permissionOwner" placeholder="www-data" autocomplete="off">
                                </label>
                                <label class="panel-field">
                                    <span class="panel-label">Group</span>
                                    <input type="text" class="panel-input panel-mono" wire:model="permissionGroup" placeholder="www-data" autocomplete="off">
                                </label>
                            </div>

                            <div class="fm-dialog-foot fm-dialog-foot--flat">
                                <button type="button" wire:click="closePermissions" class="btn btn-secondary">Cancel</button>
                                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Queue permission change</button>
                            </div>

                            <div class="panel-stack panel-stack--tight" wire:poll.3s="refreshPermissions">
                                <p class="panel-label">Recent changes</p>
                                @php($recentPermissions = $this->recentPermissionChanges())
                                @if ($recentPermissions->isEmpty())
                                    <p class="panel-subtle">No permission changes requested yet.</p>
                                @else
                                    <ul class="fm-permission-list">
                                        @foreach ($recentPermissions as $change)
                                            <li class="fm-permission-row">
                                                <span class="panel-mono panel-truncate" title="{{ $change->root }}/{{ $change->path }}">{{ $change->path === '' ? basename($change->root) : $change->path }}</span>
                                                <span class="panel-subtle">
                                                    {{ collect(['mode' => $change->mode, 'owner' => $change->owner, 'group' => $change->group])->filter()->map(fn ($v, $k) => $k.' '.$v)->implode(', ') }}
                                                    @if ($change->recursive) · recursive @endif
                                                </span>
                                                <span class="panel-status--{{ $change->status }}">{{ $change->status }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        </form>
                    </div>
                </div>
            @endif

            {{-- Terminal dialog ----------------------------------------------- --}}
            @if ($terminalOpen)
                <div class="fm-modal fm-modal--open"
                     x-data
                     x-on:keydown.escape.window="$wire.closeTerminal()">
                    <div class="fm-modal-backdrop" wire:click="closeTerminal"></div>

                    <div class="fm-dialog fm-dialog--terminal" role="dialog" aria-modal="true" aria-label="Terminal">
                        <header class="fm-dialog-head">
                            <div class="fm-grow">
                                <h2 class="fm-dialog-title">
                                    <x-filament::icon icon="heroicon-o-command-line" class="fm-tool-icon" />
                                    Terminal
                                    <span class="fm-tag">www-data</span>
                                </h2>
                                <p class="fm-dialog-sub" title="{{ $this->terminalPath() }}">{{ $this->terminalPath() }}</p>
                            </div>

                            <button type="button" wire:click="closeTerminal" class="fm-icon-btn" title="Close terminal" aria-label="Close terminal">
                                <x-filament::icon icon="heroicon-o-x-mark" class="fm-btn-icon" />
                            </button>
                        </header>

                        <div class="fm-terminal-body"
                             wire:poll.500ms="pollTerminal"
                             x-init="$nextTick(() => $el.scrollTop = $el.scrollHeight)"
                             x-on:terminal-updated.window="$nextTick(() => { $el.scrollTop = $el.scrollHeight })">
                            <p class="fm-terminal-welcome">
                                Commands run as <span class="panel-mono">www-data</span> in this directory. Type <span class="panel-mono">clear</span> to reset the output.
                            </p>

                            @forelse ($terminalCommands as $item)
                                <div class="fm-terminal-entry" wire:key="term-{{ $item['id'] }}" x-data="{ copied: false }">
                                    <div class="fm-terminal-cmd">
                                        <span class="fm-terminal-prompt">{{ $item['cwd_path'] }} $</span>
                                        <span class="fm-terminal-command">{{ $item['command'] }}</span>

                                        @if (! in_array($item['status'], ['pending', 'running'], true))
                                            <span class="fm-terminal-entry-actions">
                                                @if ($item['output'] !== '')
                                                    <button type="button"
                                                            class="fm-terminal-mini"
                                                            x-on:click="navigator.clipboard?.writeText($refs.out?.innerText ?? ''); copied = true; setTimeout(() => copied = false, 1200)"
                                                            x-text="copied ? 'Copied' : 'Copy'">Copy</button>
                                                @endif
                                                <a href="{{ route('admin.terminal-output', $item['id']) }}" class="fm-terminal-mini">Download</a>
                                            </span>
                                        @endif
                                    </div>

                                    @if (in_array($item['status'], ['pending', 'running'], true))
                                        <div class="fm-terminal-running">
                                            <span class="fm-spinner fm-spinner--light" aria-hidden="true"></span>
                                            Running…
                                        </div>
                                    @else
                                        @if ($item['output'] !== '')
                                            <pre class="fm-terminal-output" x-ref="out">{{ $item['output'] }}</pre>
                                        @endif

                                        @if ($item['exit_code'] !== null && $item['exit_code'] !== 0)
                                            <div class="fm-terminal-exit">exit {{ $item['exit_code'] }}</div>
                                        @endif
                                    @endif
                                </div>
                            @empty
                                <p class="fm-terminal-empty">
                                    No commands yet. Try <span class="panel-mono">ls</span>, <span class="panel-mono">pwd</span>, <span class="panel-mono">git status</span> or <span class="panel-mono">composer install</span>.
                                </p>
                            @endforelse
                        </div>

                        @if ($terminalConfirmCommand !== '')
                            <div class="fm-terminal-confirm" role="alert">
                                <div class="fm-grow">
                                    <p class="fm-terminal-confirm-title">Confirm destructive command</p>
                                    <p class="fm-terminal-confirm-text">{{ $terminalConfirmReason }}</p>
                                    <code class="fm-terminal-confirm-cmd">{{ $terminalConfirmCommand }}</code>
                                </div>
                                <div class="panel-actions">
                                    <button type="button" wire:click="cancelTerminalCommand" class="btn btn-secondary btn--small">Cancel</button>
                                    <button type="button" wire:click="confirmTerminalCommand" class="btn btn-danger btn--small">Run anyway</button>
                                </div>
                            </div>
                        @endif

                        <form class="fm-terminal-form" wire:submit.prevent="runTerminalCommand">
                            <span class="fm-terminal-form-prompt" aria-hidden="true">$</span>
                            <input type="text"
                                   class="fm-terminal-input"
                                   wire:model="terminalCommand"
                                   x-ref="terminalInput"
                                   x-init="$nextTick(() => $refs.terminalInput?.focus())"
                                   x-on:keydown.arrow-up.prevent="$wire.historyUp()"
                                   x-on:keydown.arrow-down.prevent="$wire.historyDown()"
                                   placeholder="Type a command and press Enter… (↑/↓ history)"
                                   autocomplete="off"
                                   autocapitalize="off"
                                   spellcheck="false"
                                   aria-label="Terminal command">
                            <button type="submit"
                                    class="btn btn-primary btn--small"
                                    wire:loading.attr="disabled"
                                    wire:target="runTerminalCommand">
                                Run
                            </button>
                        </form>
                    </div>
                </div>
            @endif

            {{-- Trash dialog -------------------------------------------------- --}}
            @if ($trashOpen)
                <div class="fm-modal fm-modal--open">
                    <div class="fm-modal-backdrop" wire:click="toggleTrash"></div>

                    <div class="fm-dialog fm-dialog--trash" role="dialog" aria-modal="true" aria-label="Trash">
                        <header class="fm-dialog-head">
                            <div class="fm-grow">
                                <h2 class="fm-dialog-title">
                                    <x-filament::icon icon="heroicon-o-trash" class="fm-tool-icon" />
                                    Trash
                                    @if ($trashCount > 0)
                                        <span class="fm-badge-count">{{ $trashCount }}</span>
                                    @endif
                                </h2>
                                <p class="fm-dialog-sub">Deleted items stay here until you restore or remove them permanently.</p>
                            </div>

                            <div class="panel-actions">
                                @if ($trashItems !== [])
                                    <button type="button"
                                            wire:click="emptyTrash"
                                            wire:confirm="Permanently delete every item in the trash?"
                                            wire:loading.attr="disabled"
                                            class="btn btn-danger btn--small">
                                        Empty trash
                                    </button>
                                @endif
                                <button type="button" wire:click="toggleTrash" class="fm-icon-btn" title="Close" aria-label="Close trash dialog">
                                    <x-filament::icon icon="heroicon-o-x-mark" class="fm-btn-icon" />
                                </button>
                            </div>
                        </header>

                        <div class="fm-dialog-body fm-dialog-body--flush">
                            @if ($trashItems === [])
                                <div class="fm-empty">
                                    <span class="fm-empty-icon">
                                        <x-filament::icon icon="heroicon-o-trash" class="fm-empty-svg" />
                                    </span>
                                    <p class="fm-empty-title">Trash is empty</p>
                                    <p class="panel-subtle">Deleted files and folders will appear here.</p>
                                </div>
                            @else
                                <div class="fm-trash-list">
                                    @foreach ($trashItems as $trash)
                                        <div class="fm-trash-row" wire:key="trash-{{ $trash['id'] }}">
                                            <span class="fm-file-icon fm-file-icon--{{ $trash['is_directory'] ? 'folder' : 'file' }}">
                                                <x-filament::icon
                                                    :icon="$trash['is_directory'] ? 'heroicon-s-folder' : 'heroicon-s-document-text'"
                                                    class="fm-file-svg" />
                                            </span>

                                            <div class="fm-grow">
                                                <p class="fm-trash-name panel-truncate" title="{{ $trash['path'] }}">
                                                    {{ $trash['path'] }}
                                                </p>
                                                <p class="panel-subtle">
                                                    {{ basename($trash['root']) ?: $trash['root'] }} ·
                                                    {{ \Illuminate\Support\Carbon::parse($trash['deleted_at'])->diffForHumans() }}
                                                    @if ($trash['size'] !== null)
                                                        · {{ \App\Services\Files\FileManager::humanSize($trash['size']) }}
                                                    @endif
                                                </p>
                                            </div>

                                            <div class="fm-trash-actions">
                                                <button type="button"
                                                        wire:click="restoreTrash(@js($trash['id']))"
                                                        wire:loading.attr="disabled"
                                                        class="btn btn-secondary btn--small">
                                                    Restore
                                                </button>
                                                <button type="button"
                                                        wire:click="deleteTrashItem(@js($trash['id']))"
                                                        wire:confirm="Permanently delete {{ $trash['path'] }}?"
                                                        wire:loading.attr="disabled"
                                                        class="btn btn-danger btn--small">
                                                    Delete forever
                                                </button>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @endif

            {{-- Editor dialog ------------------------------------------------- --}}
            @if ($editorOpen)
                <div class="fm-modal fm-modal--open fm-modal--editor"
                     x-data
                     x-on:keydown.escape.window="$wire.closeEditor()">
                    <div class="fm-modal-backdrop" aria-hidden="true"></div>

                    <div class="fm-dialog fm-dialog--editor" role="dialog" aria-modal="true" aria-label="Edit file">
                        <header class="fm-dialog-head">
                            <div class="fm-grow">
                                <h2 class="fm-dialog-title">
                                    <span class="fm-file-icon fm-file-icon--{{ $this->entryVisual(['name' => basename($editorPath), 'is_directory' => false])['tone'] }}">
                                        <x-filament::icon
                                            :icon="$this->entryVisual(['name' => basename($editorPath), 'is_directory' => false])['icon']"
                                            class="fm-file-svg" />
                                    </span>
                                    {{ basename($editorPath) }}
                                </h2>
                                <p class="fm-dialog-sub" title="{{ $editorPath }}">
                                    {{ $editorPath }} ·
                                    {{ \App\Services\Files\FileManager::humanSize(strlen($editorContents)) }} ·
                                    UTF-8
                                </p>
                            </div>

                            <div class="panel-actions">
                                <button type="button"
                                        wire:click="saveFile"
                                        wire:loading.attr="disabled"
                                        class="btn btn-primary">
                                    <x-filament::icon icon="heroicon-o-check" class="fm-btn-icon" />
                                    Save file
                                </button>
                                <button type="button" wire:click="closeEditor" class="btn btn-secondary">
                                    Close
                                </button>
                            </div>
                        </header>

                        @error('editorContents')
                            <p class="panel-text-danger fm-editor-error">{{ $message }}</p>
                        @enderror

                        <div class="fm-editor-shell fm-editor-shell--modal"
                             wire:ignore
                             x-data="fileEditor({ property: 'editorContents', language: @js($this->editorLanguage()), saveEvent: 'saveFile' })">
                            <div x-ref="mount" class="fm-codemirror"></div>
                            <textarea x-ref="textarea"
                                      class="fm-editor"
                                      rows="24"
                                      spellcheck="false"
                                      autocomplete="off"
                                      wire:model="editorContents"
                                      aria-label="Contents of {{ $editorPath }}">{{ $editorContents }}</textarea>
                        </div>

                        <footer class="fm-dialog-foot">
                            <span class="panel-subtle">Press Ctrl+S (⌘S) to save quickly.</span>
                            <button type="button" wire:click="closeEditor" class="btn btn-secondary btn--small">
                                Close editor
                            </button>
                        </footer>
                    </div>
                </div>
            @endif
        @endif
    </div>
</x-filament-panels::page>
