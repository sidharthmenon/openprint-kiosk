@props([
  'label',
  'route' => '#',
  'permissions' => null,
])

@php
  $isNamedRoute = Route::has($route);
  // Child routes count as active too, e.g. admin.assets.show highlights admin.assets.
  $isActive = $isNamedRoute && Route::is($route, $route.'.*');
  $isVisible = blank($permissions) || Gate::allows($permissions);
@endphp

@if($isVisible)
  <a
    href="{{ $isNamedRoute ? route($route) : $route }}"
    @if($isActive) aria-current="page" @endif
    @class([
      'flex h-9 items-center gap-2 rounded-md px-3 text-sm transition-colors focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50',
      'bg-accent font-medium text-foreground' => $isActive,
      'text-muted-foreground hover:bg-accent/60 hover:text-foreground' => ! $isActive,
    ])
  >
    @if($slot->isNotEmpty())
      <span class="flex shrink-0 items-center [&_svg]:size-4">
        {{ $slot }}
      </span>
    @endif

    <span class="truncate">{{ $label }}</span>
  </a>
@endif
