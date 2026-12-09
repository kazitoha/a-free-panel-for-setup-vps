import { basicSetup } from 'codemirror';
import { EditorState } from '@codemirror/state';
import { EditorView, keymap } from '@codemirror/view';
import { oneDark } from '@codemirror/theme-one-dark';
import { php } from '@codemirror/lang-php';
import { javascript } from '@codemirror/lang-javascript';
import { css } from '@codemirror/lang-css';
import { html } from '@codemirror/lang-html';
import { json } from '@codemirror/lang-json';
import { markdown } from '@codemirror/lang-markdown';

const languageExtensions = {
    php: () => php(),
    javascript: () => javascript(),
    css: () => css(),
    html: () => html(),
    json: () => json(),
    markdown: () => markdown(),
};

const isDark = () => document.documentElement.classList.contains('dark');

function registerFileEditor(Alpine) {
    if (Alpine.__fileEditorRegistered) {
        return;
    }

    Alpine.__fileEditorRegistered = true;

    Alpine.data('fileEditor', ({ property = 'editorContents', language = 'text', saveEvent = '' } = {}) => ({
        view: null,
        syncing: false,

        init() {
            const textarea = this.$refs.textarea;

            if (!textarea) {
                return;
            }

            const initial = textarea.value ?? '';
            const extensions = [
                basicSetup,
                EditorView.lineWrapping,
                EditorView.theme({
                    '&': { fontSize: '12.5px' },
                    '.cm-content, .cm-gutter': { fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace' },
                }),
                EditorView.updateListener.of((update) => {
                    if (!update.docChanged || this.syncing) {
                        return;
                    }

                    this.push(update.state.doc.toString());
                }),
            ];

            const languageExtension = languageExtensions[language]?.();

            if (languageExtension) {
                extensions.push(languageExtension);
            }

            if (isDark()) {
                extensions.push(oneDark);
            }

            if (saveEvent) {
                extensions.push(
                    keymap.of([
                        {
                            key: 'Mod-s',
                            preventDefault: true,
                            run: () => {
                                this.$wire[saveEvent]?.();

                                return true;
                            },
                        },
                    ]),
                );
            }

            this.view = new EditorView({
                state: EditorState.create({ doc: initial, extensions }),
                parent: this.$refs.mount,
            });

            textarea.classList.add('hidden');
            textarea.setAttribute('tabindex', '-1');
            textarea.setAttribute('aria-hidden', 'true');

            this.$wire.$watch(property, (value) => {
                if (typeof value !== 'string' || !this.view) {
                    return;
                }

                if (value === this.view.state.doc.toString()) {
                    return;
                }

                this.syncing = true;
                this.view.dispatch({
                    changes: { from: 0, to: this.view.state.doc.length, insert: value },
                });
                this.syncing = false;
            });
        },

        push(value) {
            this.$wire.set(property, value, false);
        },

        destroy() {
            this.view?.destroy();
            this.view = null;
            this.$refs.textarea?.classList.remove('hidden');
        },
    }));
}

document.addEventListener('alpine:init', () => {
    if (window.Alpine) {
        registerFileEditor(window.Alpine);
    }
});

if (window.Alpine) {
    registerFileEditor(window.Alpine);
}
