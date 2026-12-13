<div class="flex w-full max-w-sm flex-col gap-6">
    <a href="/" class="flex items-center justify-center gap-3">
        <img src="/img/logo.svg" alt="" class="h-12 w-12">
        <span class="text-xl font-semibold">{{ config('app.name') }}</span>
    </a>

    <div class="rounded-lg border border-border bg-background">
        <div class="flex flex-col gap-1.5 p-6 pb-0">
            <h1 class="text-xl font-semibold tracking-tight">Forgot your password</h1>
            <p class="text-sm text-muted-foreground">Enter your email and we will send you a reset link.</p>
        </div>

        <form wire:submit="login" class="flex flex-col gap-6 p-6">
            {{ $this->form }}

            <x-filament::button type="submit" class="w-full">
                Send reset link
            </x-filament::button>
        </form>
    </div>

    <p class="text-center text-sm text-muted-foreground">
        Remembered it? <a href="{{ route('login') }}" class="font-medium text-foreground underline underline-offset-4">Back to login</a>
    </p>
</div>
