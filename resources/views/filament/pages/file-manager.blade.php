<x-filament-panels::page>
    {{-- CodeMirror is only needed here, so it is not part of the global admin bundle. --}}
    @vite('resources/js/file-editor.js')

    @php
        $crumbs = $this->breadcrumbs();
        $zipEnabled = class_exists(\ZipArchive::class);
        $selectedCount = count($selected);
        $trashCount = count($trashItems);
        $uploadMaxKb = (int) config('panel.file_manager_upload_max_kb');
        $uploadMaxMb = (int) floor($uploadMaxKb / 1024);
        $currentFolder = $path === '' ? basename($root) ?: $root : basename($path);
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
            {{-- Header / context ------------------------------------------------ --}}
            <section class="fm-hero">
                <div class="fm-hero-head">
                    <div class="fm-grow">
                        <p class="panel-subtle">Browsing</p>
                        <h2 class="panel-title">{{ $currentFolder }}</h2>
                        <p class="fm-hero-path" title="{{ $root . ($path !== '' ? '/' . $path : '') }}">
                            {{ $root }}@if ($path !== '')/<span class="text-gray-950 dark:text-white">{{ $path }}</span>@endif
                        </p>
                    </div>

                    <div class="panel-actions">
                        <label class="panel-checkbox">
                            <input type="checkbox" wire:model.live="showHidden">
                            Show hidden
                        </label>
                        <button type="button" wire:click="reload" class="btn btn-secondary">
                            Refresh
                        </button>
                        <button type="button" wire:click="toggleTrash" class="btn {{ $trashOpen ? 'btn-primary' : 'btn-secondary' }}">
                            Trash{{ $trashCount > 0 ? " ({$trashCount})" : '' }}
                        </button>
                    </div>
                </div>

                <div class="fm-stat-grid">
                    <div class="fm-stat">
                        <p class="fm-stat-label">Items</p>
                        <p class="fm-stat-value">{{ count($entries) }}</p>
                    </div>
                    <div class="fm-stat">
                        <p class="fm-stat-label">Size (files here)</p>
                        <p class="fm-stat-value">{{ $this->directorySize() }}</p>
                    </div>
                    <div class="fm-stat">
                        <p class="fm-stat-label">Selected</p>
                        <p class="fm-stat-value">{{ $selectedCount }}</p>
                    </div>
                    <div class="fm-stat">
                        <p class="fm-stat-label">Root</p>
                        <p class="fm-stat-value" title="{{ $root }}">{{ basename($root) ?: $root }}</p>
                    </div>
                </div>

                <div class="panel-row">
                    <div class="fm-grow">
                        <label class="panel-label" for="fm-root">Root directory</label>
                        <x-filament::input.wrapper class="fm-root-select">
                            <x-filament::input.select id="fm-root" wire:model.live="root">
                                @foreach ($roots as $rootPath)
                                    <option value="{{ $rootPath }}">{{ $rootPath }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </div>
                </div>

                <nav class="fm-breadcrumbs" aria-label="Breadcrumb">
                    <button type="button" wire:click="openDirectory('')" class="fm-crumb" title="{{ $root }}">
                        {{ basename($root) ?: $root }}
                    </button>

                    @foreach ($crumbs as $index => $crumb)
                        <span class="fm-crumb-sep" aria-hidden="true">/</span>

                        @if ($loop->last)
                            <span class="fm-crumb-current">{{ $crumb }}</span>
                        @else
                            <button type="button"
                                    wire:click="openBreadcrumb({{ $index }})"
                                    class="fm-crumb">
                                {{ $crumb }}
                            </button>
                        @endif
                    @endforeach
                </nav>
            </section>

            {{-- Create + upload ------------------------------------------------ --}}
            <div class="panel-grid-2">
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div>
                        <h2 class="fm-section-title">
                            <x-filament::icon icon="heroicon-o-plus-circle" class="fm-section-icon" />
                            Create
                        </h2>
                        <p class="panel-subtle">Inside <span class="panel-mono">{{ $path === '' ? '/' : $path.'/' }}</span></p>
                    </div>

                    <x-filament::input.wrapper>
                        <x-filament::input
                            id="fm-new-name"
                            type="text"
                            wire:model="newName"
                            wire:keydown.enter="createFile"
                            placeholder="file.txt or new-folder"
                            autocomplete="off"
                        />
                    </x-filament::input.wrapper>

                    @error('newName')
                        <p class="panel-text-danger">{{ $message }}</p>
                    @enderror

                    <div class="panel-actions">
                        <button type="button"
                                wire:click="createFile"
                                wire:loading.attr="disabled"
                                class="btn btn-primary">
                            New file
                        </button>
                        <button type="button"
                                wire:click="createFolder"
                                wire:loading.attr="disabled"
                                class="btn btn-secondary">
                            New folder
                        </button>
                    </div>
                </section>

                <section class="panel-card panel-card--padded panel-stack--tight"
                         x-data="{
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
                         }">
                    <div>
                        <h2 class="fm-section-title">
                            <x-filament::icon icon="heroicon-o-arrow-up-tray" class="fm-section-icon" />
                            Upload
                        </h2>
                        <p class="panel-subtle">Drop files into the current folder. Maximum {{ $uploadMaxMb }} MB per file.</p>
                    </div>

                    <input type="file"
                           wire:model="uploads"
                           multiple
                           x-on:change="checkSizes($event)"
                           x-on:livewire-upload-error="sizeError = 'The upload failed on the server. Check PHP upload_max_filesize / post_max_size.'"
                           class="fm-file-input"
                           aria-label="Files to upload">

                    <p class="panel-text-danger" x-show="sizeError" x-cloak x-text="sizeError"></p>

                    <div wire:loading wire:target="uploads" class="panel-subtle">
                        Uploading… <span wire:loading.delay class="panel-dim">(large files take a moment)</span>
                    </div>

                    @if ($uploads !== [])
                        <div class="fm-upload-list">
                            @foreach ($uploads as $upload)
                                @if (is_object($upload))
                                    <span class="fm-chip">
                                        {{ $upload->getClientOriginalName() }}
                                        <span class="panel-dim">{{ \App\Services\FileManager::humanSize($upload->getSize()) }}</span>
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

                    <div class="panel-actions">
                        <button type="button"
                                wire:click="uploadFiles"
                                wire:loading.attr="disabled"
                                wire:target="uploads,uploadFiles"
                                class="btn btn-primary">
                            Upload files
                        </button>
                        <label class="panel-checkbox">
                            <input type="checkbox" wire:model="overwriteOnExtract">
                            Overwrite when extracting
                        </label>
                    </div>
                </section>
            </div>

            {{-- Trash ---------------------------------------------------------- --}}
            @if ($trashOpen)
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div class="panel-row">
                        <div>
                            <h2 class="fm-section-title">
                                <x-filament::icon icon="heroicon-o-trash" class="fm-section-icon" />
                                Trash
                                @if ($trashCount > 0)
                                    <span class="fm-badge-count">{{ $trashCount }}</span>
                                @endif
                            </h2>
                            <p class="panel-subtle">Deleted items stay here until you restore or remove them permanently.</p>
                        </div>

                        <div class="panel-actions">
                            @if ($trashItems !== [])
                                <button type="button"
                                        wire:click="emptyTrash"
                                        wire:confirm="Permanently delete every item in the trash?"
                                        wire:loading.attr="disabled"
                                        class="btn btn-danger">
                                    Empty trash
                                </button>
                            @endif
                            <button type="button" wire:click="toggleTrash" class="btn btn-secondary">
                                Hide
                            </button>
                        </div>
                    </div>

                    @if ($trashItems === [])
                        <p class="panel-subtle">Trash is empty.</p>
                    @else
                        <div class="panel-list">
                            @foreach ($trashItems as $trash)
                                <div class="panel-list-row" wire:key="trash-{{ $trash['id'] }}">
                                    <div class="fm-grow">
                                        <p class="panel-mono panel-truncate">
                                            {{ $trash['path'] }}
                                            @if ($trash['is_directory'])
                                                <span class="panel-dim">(folder)</span>
                                            @endif
                                        </p>
                                        <p class="panel-subtle">
                                            {{ $trash['root'] }} ·
                                            {{ \Illuminate\Support\Carbon::parse($trash['deleted_at'])->diffForHumans() }}
                                            @if ($trash['size'] !== null)
                                                · {{ \App\Services\FileManager::humanSize($trash['size']) }}
                                            @endif
                                        </p>
                                    </div>

                                    <div class="fm-actions">
                                        <button type="button"
                                                wire:click="restoreTrash(@js($trash['id']))"
                                                wire:loading.attr="disabled"
                                                class="fm-action">
                                            Restore
                                        </button>
                                        <button type="button"
                                                wire:click="deleteTrashItem(@js($trash['id']))"
                                                wire:confirm="Permanently delete {{ $trash['path'] }}?"
                                                wire:loading.attr="disabled"
                                                class="fm-action fm-action--danger">
                                            Delete forever
                                        </button>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endif

            {{-- Listing -------------------------------------------------------- --}}
            <section class="panel-card panel-card--clip">
                <div class="fm-toolbar">
                    <div class="fm-toolbar-left">
                        <span class="fm-pill {{ $selectedCount > 0 ? 'fm-pill--active' : '' }}">
                            {{ $selectedCount }} selected
                        </span>
                        <button type="button" wire:click="selectAll" class="btn btn-secondary">
                            Select all
                        </button>
                        @if ($selectedCount > 0)
                            <button type="button" wire:click="clearSelection" class="btn btn-secondary">
                                Clear
                            </button>
                        @endif
                    </div>

                    <div class="fm-toolbar-right">
                        @if ($selectedCount > 0)
                            <button type="button"
                                    wire:click="bulkZip"
                                    wire:loading.attr="disabled"
                                    class="btn btn-secondary">
                                Zip
                            </button>
                            <button type="button"
                                    wire:click="beginTransfer('copy')"
                                    class="btn btn-secondary">
                                Copy to…
                            </button>
                            <button type="button"
                                    wire:click="beginTransfer('move')"
                                    class="btn btn-secondary">
                                Move to…
                            </button>
                            <button type="button"
                                    wire:click="bulkTrash"
                                    wire:confirm="Move {{ $selectedCount }} selected item(s) to the trash?"
                                    wire:loading.attr="disabled"
                                    class="btn btn-danger">
                                Delete
                            </button>
                        @else
                            <span class="panel-subtle">Select items to zip, move, copy or delete.</span>
                        @endif
                    </div>
                </div>

                @if ($transferAction !== null)
                    <div class="px-4 py-3 border-b border-gray-950/5 dark:border-white/10">
                        <div class="fm-transfer">
                            <div class="panel-row">
                                <div class="fm-grow">
                                    <p class="panel-label">
                                        {{ $transferAction === 'move' ? 'Move' : 'Copy' }}
                                        {{ $selectedCount }} {{ \Illuminate\Support\Str::plural('item', $selectedCount) }} into
                                    </p>
                                    <p class="panel-mono">{{ $destinationPath === '' ? '/' : $destinationPath.'/' }}</p>
                                </div>

                                <div class="panel-actions">
                                    <button type="button"
                                            wire:click="confirmTransfer"
                                            wire:loading.attr="disabled"
                                            class="btn btn-primary">
                                        {{ $transferAction === 'move' ? 'Move here' : 'Copy here' }}
                                    </button>
                                    <button type="button" wire:click="cancelTransfer" class="btn btn-secondary">
                                        Cancel
                                    </button>
                                </div>
                            </div>

                            <div class="fm-actions">
                                @if ($destinationPath !== '')
                                    <button type="button" wire:click="destinationUp" class="fm-chip fm-chip--button">
                                        ← Up
                                    </button>
                                @endif

                                @forelse ($destinationFolders as $folder)
                                    <button type="button"
                                            wire:click="browseDestination(@js($folder['path']))"
                                            class="fm-chip fm-chip--button">
                                        {{ $folder['name'] }}/
                                    </button>
                                @empty
                                    <span class="panel-subtle">No subfolders here — use this folder or go up.</span>
                                @endforelse
                            </div>
                        </div>
                    </div>
                @endif

                <div class="panel-table-wrap">
                    <table class="panel-table">
                        <thead>
                            <tr>
                                <th class="fm-check-col"><span class="sr-only">Select</span></th>
                                <th>Name</th>
                                <th>Size</th>
                                <th>Modified</th>
                                <th class="fm-actions-col">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @if ($path !== '')
                                <tr>
                                    <td colspan="5">
                                        <div class="panel-row">
                                            <button type="button" wire:click="goUp" class="fm-link">
                                                ← Parent directory
                                            </button>
                                            <button type="button"
                                                    wire:click="zipCurrent"
                                                    wire:loading.attr="disabled"
                                                    class="fm-action">
                                                Download this folder as .zip
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endif

                            @forelse ($entries as $entry)
                                <tr wire:key="fm-{{ md5($entry['path']) }}" class="{{ in_array($entry['path'], $selected, true) ? 'fm-row-selected' : '' }}">
                                    <td class="fm-check-col">
                                        @unless ($entry['protected'])
                                            <input type="checkbox"
                                                   class="fm-checkbox"
                                                   value="{{ $entry['path'] }}"
                                                   wire:model.live="selected"
                                                   aria-label="Select {{ $entry['name'] }}">
                                        @endunless
                                    </td>
                                    <td>
                                        <div class="fm-name">
                                            <x-filament::icon
                                                :icon="$entry['is_directory'] ? 'heroicon-o-folder' : ($entry['protected'] ? 'heroicon-o-lock-closed' : 'heroicon-o-document')"
                                                class="fm-icon"
                                            />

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
                                                <span class="panel-mono panel-truncate" title="{{ $entry['path'] }}">{{ $entry['name'] }}</span>
                                            @endif

                                            @if ($entry['is_link'])
                                                <span class="panel-dim">link</span>
                                            @endif

                                            @if ($entry['protected'])
                                                <span class="fm-badge">protected</span>
                                            @endif
                                        </div>
                                    </td>

                                    <td class="fm-nowrap">
                                        {{ \App\Services\FileManager::humanSize($entry['size']) }}
                                    </td>

                                    <td class="fm-nowrap panel-subtle">{{ $entry['modified_at'] }}</td>

                                    <td>
                                        @if ($renamingPath === $entry['path'])
                                            <div class="fm-actions">
                                                <input type="text"
                                                       class="fm-inline-input"
                                                       wire:model="renameValue"
                                                       wire:keydown.enter="renameItem"
                                                       aria-label="New name for {{ $entry['name'] }}">

                                                <button type="button" wire:click="renameItem" class="fm-action">
                                                    Save
                                                </button>
                                                <button type="button" wire:click="cancelRename" class="fm-action">
                                                    Cancel
                                                </button>
                                            </div>
                                        @else
                                            <div class="fm-actions">
                                                @if ($entry['is_directory'])
                                                    <button type="button"
                                                            wire:click="openEntry({{ $loop->index }})"
                                                            class="fm-action">
                                                        Open
                                                    </button>
                                                @elseif ($entry['editable'] && ! $entry['protected'])
                                                    <button type="button"
                                                            wire:click="openEntry({{ $loop->index }})"
                                                            class="fm-action">
                                                        Edit
                                                    </button>
                                                @endif

                                                @if (! $entry['is_directory'])
                                                    <button type="button"
                                                            wire:click="downloadEntry({{ $loop->index }})"
                                                            class="fm-action">
                                                        Download
                                                    </button>
                                                @endif

                                                @if (! $entry['protected'] && $zipEnabled)
                                                    @if ($entry['is_directory'] || str_ends_with(strtolower($entry['name']), '.zip'))
                                                        <button type="button"
                                                                wire:click="zipEntry({{ $loop->index }})"
                                                                wire:loading.attr="disabled"
                                                                class="fm-action">
                                                            Zip
                                                        </button>
                                                    @endif

                                                    @if (! $entry['is_directory'] && str_ends_with(strtolower($entry['name']), '.zip'))
                                                        <button type="button"
                                                                wire:click="extractEntry({{ $loop->index }})"
                                                                wire:confirm="Extract {{ $entry['name'] }} into this folder?"
                                                                wire:loading.attr="disabled"
                                                                class="fm-action">
                                                            Extract
                                                        </button>
                                                    @endif
                                                @endif

                                                @if (! $entry['protected'])
                                                    <button type="button"
                                                            wire:click="startRenameEntry({{ $loop->index }})"
                                                            class="fm-action">
                                                        Rename
                                                    </button>

                                                    <button type="button"
                                                            wire:click="deleteEntry({{ $loop->index }})"
                                                            wire:confirm="Move {{ $entry['name'] }} to the trash? You can restore it later."
                                                            class="fm-action fm-action--danger">
                                                        Delete
                                                    </button>
                                                @endif
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5">
                                        <div class="fm-empty">
                                            <p class="fm-empty-title">This folder is empty</p>
                                            <p class="panel-subtle">Create a file/folder or upload something to get started.</p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            @if ($editorOpen)
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div class="panel-row">
                        <div class="fm-grow">
                            <h3 class="fm-section-title">
                                <x-filament::icon icon="heroicon-o-pencil-square" class="fm-section-icon" />
                                Editing file
                            </h3>
                            <p class="panel-mono panel-truncate" title="{{ $editorPath }}">
                                {{ $editorPath }}
                            </p>
                            <p class="panel-subtle">
                                {{ \App\Services\FileManager::humanSize(strlen($editorContents)) }} ·
                                saved as UTF-8 text
                            </p>
                        </div>

                        <div class="panel-actions">
                            <button type="button"
                                    wire:click="saveFile"
                                    wire:loading.attr="disabled"
                                    class="btn btn-primary">
                                Save file
                            </button>
                            <button type="button" wire:click="closeEditor" class="btn btn-secondary">
                                Close
                            </button>
                        </div>
                    </div>

                    @error('editorContents')
                        <p class="panel-text-danger">{{ $message }}</p>
                    @enderror

                    <div class="fm-editor-shell"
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
                </section>
            @endif
        @endif
    </div>
</x-filament-panels::page>
