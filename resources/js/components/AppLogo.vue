<script setup lang="ts">
withDefaults(
    defineProps<{
        /** `full` includes the Goodform wordmark; `mark` is the symbol alone. */
        variant?: 'full' | 'mark';
    }>(),
    { variant: 'full' },
);
</script>

<template>
    <span
        class="inline-flex shrink-0 items-center gap-[0.32em] font-logo leading-none font-bold tracking-[-0.01em] text-foreground"
        role="img"
        aria-label="Goodform"
        data-testid="app-logo"
    >
        <img src="/favicon.svg" alt="" class="size-[1.3em]" aria-hidden="true" />
        <span v-if="variant === 'full'" aria-hidden="true">goodform<span class="text-[#6450a0] dark:text-[#bfabff]">.</span></span>
    </span>
</template>
