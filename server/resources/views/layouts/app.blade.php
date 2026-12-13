<x-layouts.base>
    {{-- open = false: sidebar shown on desktop, hidden on mobile. open = true: the reverse. --}}
    <div class="min-h-screen bg-background text-foreground" x-data="{ open: false }">

        {{-- Mobile backdrop --}}
        <div
            x-cloak
            x-show="open"
            x-transition.opacity
            x-on:click="open = false"
            class="fixed inset-0 z-30 bg-black/50 md:hidden"
        ></div>

        <aside
            :class="open ? 'translate-x-0 md:-translate-x-full' : '-translate-x-full md:translate-x-0'"
            class="fixed inset-y-0 left-0 z-40 flex w-64 -translate-x-full flex-col border-r border-border bg-background transition-transform duration-200 ease-in-out md:translate-x-0"
        >
            <div class="flex h-full flex-col bg-muted/40">
                <div class="flex h-14 shrink-0 items-center border-b border-border px-4">
                    <a href="/home" class="flex items-center gap-2">
                        <img src="/img/logo.svg" alt="" class="h-8 w-8">
                        <span class="font-semibold">{{ config('app.name') }}</span>
                    </a>
                </div>

                <nav class="flex-1 overflow-y-auto">
                    <x-sidebar />
                </nav>

                <div class="shrink-0 border-t border-border px-4 py-3 text-xs text-muted-foreground">
                    &copy; {{ config('app.name') }}
                </div>
            </div>
        </aside>

        <div
            :class="open ? 'md:pl-0' : 'md:pl-64'"
            class="flex min-h-screen flex-col transition-[padding] duration-200 ease-in-out md:pl-64"
        >
            <header class="sticky top-0 z-20 flex h-14 shrink-0 items-center gap-3 border-b border-border bg-background/95 px-4 backdrop-blur supports-[backdrop-filter]:bg-background/80 md:px-6">
                <button
                    type="button"
                    x-on:click="open = !open"
                    class="-ml-1 inline-flex size-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-accent hover:text-foreground focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    aria-label="Toggle sidebar"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-4" aria-hidden="true"><path d="M4 6a2 2 0 0 1 2 -2h12a2 2 0 0 1 2 2v12a2 2 0 0 1 -2 2h-12a2 2 0 0 1 -2 -2z" /><path d="M9 4v16" /></svg>
                </button>

                @isset($title)
                    <div class="h-4 w-px bg-border"></div>
                    <h1 class="truncate text-sm font-medium">{{ $title }}</h1>
                @endisset

                @auth
                    <div class="ml-auto">
                        <x-filament::dropdown placement="bottom-end">
                            <x-slot name="trigger">
                                <span class="flex items-center gap-2 rounded-md px-1.5 py-1 transition-colors hover:bg-accent">
                                    <span class="flex size-7 items-center justify-center rounded-full border border-border bg-muted text-xs font-medium">
                                        {{ str(auth()->user()->name)->trim()->substr(0, 1)->upper() }}
                                    </span>
                                    <span class="hidden max-w-40 truncate text-sm font-medium sm:block">{{ auth()->user()->name }}</span>
                                </span>
                            </x-slot>

                            <x-filament::dropdown.header>
                                <span class="block truncate text-sm font-medium">{{ auth()->user()->name }}</span>
                                <span class="block truncate text-xs font-normal text-muted-foreground">{{ auth()->user()->email }}</span>
                            </x-filament::dropdown.header>

                            <x-filament::dropdown.list>
                                <x-filament::dropdown.list.item tag="form" method="post" :action="route('logout')" icon="heroicon-m-arrow-right-start-on-rectangle">
                                    Logout
                                </x-filament::dropdown.list.item>
                            </x-filament::dropdown.list>
                        </x-filament::dropdown>
                    </div>
                @endauth
            </header>

            <main class="flex-1">
                <div class="mx-auto w-full max-w-7xl p-4 md:p-6 lg:p-8">
                    {{ $slot }}
                </div>
            </main>
        </div>
    </div>
</x-layouts.base>
