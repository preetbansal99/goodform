<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import type { SharedData } from '@/types';

const page = usePage<SharedData>();
</script>

<template>
    <nav
        aria-label="Goodform legal information"
        data-testid="legal-links"
        class="flex flex-wrap justify-center gap-x-4 gap-y-2 text-center text-sm text-muted-foreground [&_a]:underline [&_a]:underline-offset-4 [&_a]:hover:text-foreground"
    >
        <a :href="page.props.legal.privacy || '/privacy'" data-testid="goodform-privacy-link">{{ $t('auth.privacy_link') }}</a>
        <a :href="page.props.legal.terms || '/terms'" data-testid="goodform-terms-link">{{ $t('auth.terms_link') }}</a>
    </nav>
</template>
