<script setup lang="ts">
/** MailVolt mark: a filled envelope with a bolt at its lower right, after the ChatGPT logo in docs/brand/mailvolt-logo-chatgpt.png. The same drawing is in public/favicon.svg and docs/brand/. */
withDefaults(defineProps<{ size?: number }>(), { size: 32 });
</script>

<template>
  <svg class="brand-logo" viewBox="0 0 48 48" :width="size" :height="size" role="img" aria-label="MailVolt">
    <defs>
      <linearGradient id="mvg" x1="0" y1="0" x2="1" y2="0.35"><stop offset="0" stop-color="#4763ff"/><stop offset="1" stop-color="#8d55f6"/></linearGradient>
      <clipPath id="mvc"><rect x="3" y="9" width="42" height="30" rx="6.5"/></clipPath>
    </defs>
    <rect x="3" y="9" width="42" height="30" rx="6.5" fill="url(#mvg)"/>
    <g clip-path="url(#mvc)" fill="none" stroke="#fff" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
      <path d="M2 10.6 21.6 24.6a3.6 3.6 0 0 0 4.3 0L46 10.6"/>
      <path d="M3 36.2 16.6 24.2M31.2 24.2 33.4 26.2"/>
    </g>
    <path d="M39.9 18.3 28.1 32.3h5.6l-4.5 11.6 14.1-16.8h-6.2z" fill="#ffc60a" stroke="#ffc60a" stroke-width="0.8" stroke-linejoin="round"/>
  </svg>
</template>
