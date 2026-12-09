<x-filament-panels::page>
    @php
        $crumbs = $this->breadcrumbs();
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
            <section class="panel-card panel-card--padded panel-stack--tight">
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

                    <div class="panel-actions">
                        <label class="panel-checkbox">
                            <input type="checkbox" wire:model.live="showHidden">
                            Show hidden
                        </label>
                        <button type="button" wire:click="reload" class="btn btn-secondary">
                            Refresh
                        </button>
                    </div>
                </div>

                <nav class="fm-breadcrumbs" aria-label="Breadcrumb">
                    <button type="button" wire:click="openDirectory('')" class="fm-crumb">
                        {{ basename($root) }}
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

                <p class="panel-subtle">
                    {{ count($entries) }} {{ \Illuminate\Support\Str::plural('item', count($entries)) }}
                    · {{ $this->directorySize() }} in files
                    @if ($path !== '')
                        · <span class="panel-mono">{{ $path }}</span>
                    @endif
                </p>
            </section>

            <section class="panel-card panel-card--padded panel-stack--tight">
                <div class="panel-row">
                    <div class="fm-grow">
                        <label class="panel-label" for="fm-new-name">Create something here</label>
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
                    </div>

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
                </div>

                @error('newName')
                    <p class="panel-text-danger">{{ $message }}</p>
                @enderror
            </section>

            <section class="panel-card panel-card--clip">
                <div class="panel-table-wrap">
                    <table class="panel-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Size</th>
                                <th>Modified</th>
                                <th class="fm-actions-col">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @if ($path !== '')
                                <tr>
                                    <td colspan="4">
                                        <button type="button" wire:click="goUp" class="fm-link">
                                            ← Parent directory
                                        </button>
                                    </td>
                                </tr>
                            @endif

                            @forelse ($entries as $entry)
                                <tr wire:key="fm-{{ md5($entry['path']) }}">
                                    <td>
                                        <div class="fm-name">
                                            <x-filament::icon
                                                :icon="$entry['is_directory'] ? 'heroicon-o-folder' : 'heroicon-o-document'"
                                                class="fm-icon"
                                            />

                                            @if ($entry['is_directory'])
                                                <button type="button"
                                                        wire:click="openEntry({{ $loop->index }})"
                                                        class="fm-link">
                                                    {{ $entry['name'] }}
                                                </button>
                                            @elseif ($entry['editable'])
                                                <button type="button"
                                                        wire:click="openEntry({{ $loop->index }})"
                                                        class="fm-link">
                                                    {{ $entry['name'] }}
                                                </button>
                                            @else
                                                <span class="panel-mono">{{ $entry['name'] }}</span>
                                            @endif

                                            @if ($entry['is_link'])
                                                <span class="panel-dim">link</span>
                                            @endif
                                        </div>
                                    </td>

                                    <td class="fm-nowrap">
                                        {{ \App\Services\FileManager::humanSize($entry['size']) }}
                                    </td>

                                    <td class="fm-nowrap">{{ $entry['modified_at'] }}</td>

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
                                                @elseif ($entry['editable'])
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

                                                <button type="button"
                                                        wire:click="startRenameEntry({{ $loop->index }})"
                                                        class="fm-action">
                                                    Rename
                                                </button>

                                                <button type="button"
                                                        wire:click="deleteEntry({{ $loop->index }})"
                                                        wire:confirm="Delete {{ $entry['name'] }}? @if ($entry['is_directory']) Everything inside it will be removed. @endif This cannot be undone."
                                                        class="fm-action fm-action--danger">
                                                    Delete
                                                </button>
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="panel-table-empty">
                                        This folder is empty.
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
                            <h3 class="panel-title">Editing file</h3>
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

                    <textarea class="fm-editor"
                              rows="24"
                              spellcheck="false"
                              autocomplete="off"
                              wire:model="editorContents"
                              aria-label="Contents of {{ $editorPath }}"></textarea>
                </section>
            @endif
        @endif
    </div>
</x-filament-panels::page>
