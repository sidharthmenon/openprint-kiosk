@props([
  'label' => null,
  // Hide the whole group (label included) unless the user has at least one of these.
  'permissions' => null,
])

@if(blank($permissions) || Gate::any((array) $permissions))
  <div {{ $attributes->class('px-3 py-2') }}>
    @if(filled($label))
      <div class="flex h-8 items-center px-3 text-xs font-medium tracking-wide text-muted-foreground uppercase">
        {{ $label }}
      </div>
    @endif

    <div class="flex flex-col gap-0.5">
      {{ $slot }}
    </div>
  </div>
@endif
