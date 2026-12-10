@props(['label' => 'Loading…', 'size' => 'md'])
{{-- Fingerprint-scan loader. public/js/loader.js copies this markup, so change it here only. --}}
<span {{ $attributes->merge(['class' => 'fp-loader fp-'.$size]) }} role="status">
    <svg class="fp-mark" viewBox="0 0 48 48" aria-hidden="true" focusable="false">
        <g class="fp-ridges" fill="none" stroke-linecap="round" stroke-width="2.4">
            <path pathLength="1" d="M10.5 17C13.5 12 18.5 9 24 9s10.5 3 13.5 8"/>
            <path pathLength="1" d="M13.5 34c-1.7-3-2.5-6.3-2.5-10 0-7.2 5.8-13 13-13s13 5.8 13 13c0 1.5-.1 3-.4 4.4"/>
            <path pathLength="1" d="M18.2 37.5c-2.4-3.8-3.7-8.4-3.7-13.5 0-5.2 4.3-9.5 9.5-9.5s9.5 4.3 9.5 9.5c0 3.3.4 6.4 1.3 9.2"/>
            <path pathLength="1" d="M23 39.5c-3-4.4-4.5-9.6-4.5-15.5 0-3 2.5-5.5 5.5-5.5s5.5 2.5 5.5 5.5c0 4.3.7 8.2 2.2 11.6"/>
            <path pathLength="1" d="M24 24c0 5.6 1.2 10.6 3.8 15"/>
        </g>
        <rect class="fp-scan" x="6" y="0" width="36" height="2.6" rx="1.3"/>
    </svg>
    <span class="fp-label">{{ $label }}</span>
</span>
