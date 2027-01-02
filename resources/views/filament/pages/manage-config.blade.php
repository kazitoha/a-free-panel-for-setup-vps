<x-filament-panels::page>
    @php
        $statusTone = [
            'applied' => 'fm-level--info',
            'failed' => 'fm-level--danger',
            'cancelled' => 'fm-level--gray',
            'requested' => 'fm-level--warning',
        ];
    @endphp

    <div class="panel-stack" wire:poll.15s="reload">
        <div class="panel-page-intro">
            <div class="panel-page-intro-text">
                <h2 class="panel-title">Caddy configuration</h2>
                <p class="panel-subtle">
                    Edit configuration files safely. Changes are queued and applied by the scheduler through the restricted
                    <code>panel-caddy</code> helper.
                </p>
            </div>
            <div class="panel-actions">
                <button type="button" wire:click="reload" class="btn btn-secondary">Reload</button>
            </div>
        </div>

        @if (! $agentAvailable)
            <div class="panel-notice panel-notice--warning" role="status">
                <h2 class="panel-notice-title">The panel-caddy helper is not installed</h2>
                <p>
                    Reading works, but queued changes cannot be validated or applied until the helper and its
                    sudoers rule are installed on the server (see <code>deploy/README.md</code>).
                </p>
            </div>
        @endif

        @if (! $configReadable)
            <div class="panel-notice panel-notice--warning" role="status">
                <h2 class="panel-notice-title">Caddy configuration is not readable</h2>
                <p>
                    <code>{{ config('panel.caddy_config_path', '/etc/caddy') }}</code> is not readable by the panel user.
                    Install the helper so files can be served through it, or adjust the directory permissions.
                </p>
            </div>
        @else
            <x-panel-tabs :tabs="[
                'editor' => ['label' => 'Configuration editor', 'description' => 'Edit Caddy configuration files safely', 'icon' => 'heroicon-o-document-text'],
                'history' => ['label' => 'Recent changes', 'description' => 'Applied and queued configuration changes', 'icon' => 'heroicon-o-clock'],
            ]" :active="$tab">

            @if ($tab === 'editor')
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div class="panel-row">
                        <div class="fm-grow">
                            <label class="panel-label" for="caddy-file">Configuration file</label>
                            <x-filament::input.wrapper class="fm-root-select">
                                <x-filament::input.select id="caddy-file" wire:model.live="path">
                                    @foreach ($files as $file)
                                        <option value="{{ $file['path'] }}">
                                            {{ $file['name'] }} · {{ \App\Services\Files\FileManager::humanSize($file['size']) }}
                                        </option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                            <p class="panel-subtle">
                                Saving queues the change. The scheduler validates the whole Caddyfile, backs the file up to
                                <code>/etc/caddy/backups</code> and reloads Caddy within a minute.
                            </p>
                        </div>

                        <div class="panel-actions">
                            <button type="button"
                                    wire:click="save"
                                    wire:loading.attr="disabled"
                                    class="btn btn-primary">
                                Queue change
                            </button>
                            <button type="button"
                                    wire:click="discard"
                                    wire:loading.attr="disabled"
                                    @disabled(! $this->isDirty())
                                    class="btn btn-secondary">
                                Discard draft
                            </button>
                        </div>
                    </div>

                    @error('contents')
                        <p class="panel-text-danger">{{ $message }}</p>
                    @enderror

                    @if ($this->isDirty())
                        <p class="panel-text-danger">Unsaved draft — queue it to apply.</p>
                    @endif

                    <div class="fm-editor-shell"
                         wire:ignore
                         x-data="fileEditor({ property: 'contents', language: 'text', saveEvent: 'save' })">
                        <div x-ref="mount" class="fm-codemirror"></div>
                        <textarea x-ref="textarea"
                                  class="fm-editor"
                                  rows="26"
                                  spellcheck="false"
                                  autocomplete="off"
                                  wire:model="contents"
                                  aria-label="Contents of {{ $path }}">{{ $contents }}</textarea>
                    </div>

                    <p class="panel-subtle panel-mono panel-truncate" title="{{ $path }}">{{ $path }}</p>
                </section>
            @else
                <section class="panel-card panel-card--padded panel-stack--tight">
                    <div>
                        <h2 class="panel-title">Recent changes</h2>
                        <p class="panel-subtle">The last 20 queued configuration changes and their result.</p>
                    </div>

                    @if ($changes === [])
                        <p class="panel-subtle">No configuration changes yet.</p>
                    @else
                        <div class="panel-list">
                            @foreach ($changes as $change)
                                <div class="panel-list-row" wire:key="caddy-change-{{ $change['id'] }}">
                                    <div class="fm-grow">
                                        <p class="panel-mono panel-truncate">#{{ $change['id'] }} · {{ $change['target_path'] }}</p>
                                        <p class="panel-subtle">
                                            {{ $change['requested_by'] }} · {{ $change['created_at'] }}
                                            @if ($change['message'])
                                                · {{ \Illuminate\Support\Str::limit($change['message'], 160) }}
                                            @endif
                                        </p>
                                    </div>

                                    <div class="fm-actions">
                                        <span class="fm-level {{ $statusTone[$change['status']] ?? 'fm-level--gray' }}">
                                            {{ strtoupper($change['status']) }}
                                        </span>

                                        @if ($change['status'] === 'requested')
                                            <button type="button"
                                                    wire:click="cancelChange({{ $change['id'] }})"
                                                    class="fm-action fm-action--danger">
                                                Cancel
                                            </button>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endif
        @endif
        </x-panel-tabs>
    </div>
</x-filament-panels::page>
