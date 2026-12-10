@php($results = \App\Filament\App\Support\WorkspaceNavigation::searchResults())

<div
    class="app-menu-search"
    x-data="{
        noResults: @js($results === []),
        shortcut: /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘ K' : 'Ctrl K',
        normalize(text) {
            return text.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase('pt-BR')
        },
        filter(value) {
            const terms = this.normalize(value).trim().split(/\s+/)
            let found = false

            for (const row of this.$refs.results.children) {
                row.hidden = ! terms.every((term) => this.normalize(row.dataset.menuText).includes(term))
                found ||= ! row.hidden
            }

            this.noResults = ! found
        },
        open() {
            if (this.$refs.dialog.open) return

            this.$refs.query.value = ''
            this.filter('')
            this.$refs.dialog.showModal()
            this.$refs.results.scrollTop = 0
            this.$refs.query.focus()
        },
        handleShortcut(event) {
            if ((! event.ctrlKey && ! event.metaKey) || event.altKey || event.shiftKey || event.key.toLowerCase() !== 'k') return

            event.preventDefault()
            this.open()
        },
        handleNavigation(event) {
            const fromQuery = event.target === this.$refs.query
            const fromResult = event.target.matches('.app-menu-search-result')

            if (event.isComposing || (! fromQuery && ! fromResult)) return

            const links = [...this.$refs.results.querySelectorAll('li:not([hidden]) > a')]

            if (fromQuery && event.key === 'Enter') {
                event.preventDefault()
                links[0]?.click()
            }

            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault()
                const targets = [this.$refs.query, ...links]
                const offset = event.key === 'ArrowDown' ? 1 : -1
                const index = (targets.indexOf(event.target) + offset + targets.length) % targets.length
                targets[index].focus()
            }
        },
        follow(event) {
            if (event.ctrlKey || event.metaKey || event.altKey || event.shiftKey || event.currentTarget.target === '_blank') return

            this.$refs.dialog.close()

            if (window.matchMedia('(width < 64rem)').matches) {
                this.$store.sidebar.close()
            }
        },
    }"
    x-on:keydown.window="handleShortcut($event)"
>
    <button
        type="button"
        class="app-menu-search-trigger"
        aria-label="Buscar no menu"
        aria-keyshortcuts="Control+K Meta+K"
        aria-haspopup="dialog"
        aria-controls="app-menu-search-dialog"
        x-on:click="open()"
        x-tooltip="$store.sidebar.isOpen ? false : 'Buscar no menu'"
    >
        <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::OutlinedMagnifyingGlass" />
        <span x-show="$store.sidebar.isOpen">Buscar no menu</span>
        <kbd x-show="$store.sidebar.isOpen" x-text="shortcut" aria-hidden="true"></kbd>
    </button>

    <template x-teleport="body">
        <dialog
            id="app-menu-search-dialog"
            class="app-menu-search-dialog"
            aria-labelledby="app-menu-search-title"
            x-ref="dialog"
            x-on:click.self="$el.close()"
            x-on:keydown.escape.prevent="$el.close()"
            x-on:keydown="handleNavigation($event)"
        >
            <div class="app-menu-search-content">
                <h2 id="app-menu-search-title" class="sr-only">Buscar no menu</h2>

                <div class="app-menu-search-field">
                    <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::OutlinedMagnifyingGlass" />
                    <input
                        type="search"
                        aria-label="Nome da página ou seção"
                        placeholder="Buscar página ou seção…"
                        autocomplete="off"
                        x-ref="query"
                        x-on:input="filter($el.value)"
                        autofocus
                    >
                    <button type="button" aria-label="Fechar busca" x-on:click="$refs.dialog.close()">
                        <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::OutlinedXMark" />
                    </button>
                </div>

                <ul class="app-menu-search-results" x-ref="results">
                    @foreach ($results as ['group' => $group, 'item' => $item, 'url' => $url])
                        <li data-menu-text="{{ $item->getLabel() }} {{ $group }}">
                            <a
                                class="app-menu-search-result"
                                {{ \Filament\Support\generate_href_html($url, $item->shouldOpenUrlInNewTab()) }}
                                x-on:click="follow($event)"
                            >
                                {{ \Filament\Support\generate_icon_html($item->getIcon() ?? \Filament\Support\Icons\Heroicon::OutlinedDocument) }}
                                <span>
                                    <strong>{{ $item->getLabel() }}</strong>
                                    @if ($group && $group !== $item->getLabel())
                                        <small>{{ $group }}</small>
                                    @endif
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>

                <p class="app-menu-search-empty" role="status" x-show="noResults" x-cloak>Nenhuma página encontrada.</p>
            </div>
        </dialog>
    </template>
</div>
