<script setup lang="ts">
const props = defineProps<{ text: string }>();
const toast = useToast();
function copy() {
  navigator.clipboard?.writeText(props.text).then(() => toast('ok', 'Copied')).catch(() => toast('bad', 'Copy failed'));
}
</script>

<template>
  <button class="btn sm ghost" title="Copy" @click.stop="copy">Copy</button>
</template>
