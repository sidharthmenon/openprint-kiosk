<div class="flex w-full max-w-sm flex-col gap-6">
    <a href="/" class="flex items-center justify-center gap-3">
        <img src="/img/logo.svg" alt="" class="h-12 w-12">
        <span class="text-xl font-semibold">{{ config('app.name') }}</span>
    </a>

    <div class="rounded-lg border border-border bg-background">
        <div class="flex flex-col gap-1.5 p-6 pb-0">
            <h1 class="text-xl font-semibold tracking-tight">Login to your account</h1>
            <p class="text-sm text-muted-foreground">Enter your email and password to continue.</p>
        </div>

        <div class="flex flex-col gap-4 p-6 pb-0">
            <x-filament::button tag="a" :href="route('login.google')" color="gray" outlined class="w-full">
                Login with Google
            </x-filament::button>

            <div class="flex items-center gap-3 text-xs text-muted-foreground">
                <span class="h-px flex-1 bg-border"></span>
                or
                <span class="h-px flex-1 bg-border"></span>
            </div>
        </div>

        <form wire:submit="login" class="flex flex-col gap-6 p-6">
            {{ $this->form }}

            <x-filament::button type="submit" class="w-full">
                Login
            </x-filament::button>
        </form>
    </div>
</div>
