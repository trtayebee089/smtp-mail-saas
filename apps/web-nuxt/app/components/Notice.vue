<script setup lang="ts">
const props = withDefaults(defineProps<{ tone?: 'info' | 'warn' | 'bad' | 'plain' }>(), { tone: 'info' });
</script>

<template>
  <div :class="['notice', props.tone === 'plain' ? '' : props.tone]">
    <Icon :name="props.tone === 'warn' || props.tone === 'bad' ? 'alert' : 'info'" />
    <div><slot /></div>
  </div>
</template>
