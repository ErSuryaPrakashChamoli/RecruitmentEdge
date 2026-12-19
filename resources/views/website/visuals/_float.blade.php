{{-- A small floating card over an illustration: $pos (a corner class), $icon, $title, $sub, $tone (optional). --}}
<div class="ps-float {{ $pos }}"><i class="{{ $tone ?? '' }}">{{ svg($icon) }}</i><div><b>{{ $title }}</b><span>{{ $sub }}</span></div></div>
