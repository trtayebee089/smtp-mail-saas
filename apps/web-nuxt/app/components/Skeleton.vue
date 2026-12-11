<script setup lang="ts">
const props = withDefaults(defineProps<{ h?: number; w?: number | string }>(), { h: 14, w: '100%' });
</script>

<template>
  <div class="skeleton" :style="{ height: `${props.h}px`, width: typeof props.w === 'number' ? `${props.w}px` : props.w }" />
</template>
