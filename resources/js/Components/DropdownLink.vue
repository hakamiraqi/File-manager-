<script setup>
import { Link } from '@inertiajs/vue3';

// With an href it is an Inertia link. Without one (a menu item that opens a dialog, as="button")
// it is a plain button: an Inertia <Link> without an href visits the current page again, which
// reset the page and closed the dialog the item had just opened (2026-11-28).
defineProps({
    href: {
        type: String,
        default: null,
    },
});

const classes = 'block w-full px-4 py-2 text-start text-sm leading-5 text-gray-700 transition duration-150 ease-in-out hover:bg-gray-100 focus:bg-gray-100 focus:outline-none dark:text-gray-300 dark:hover:bg-gray-800 dark:focus:bg-gray-800 disabled:opacity-50';
</script>

<template>
    <Link v-if="href" :href="href" :class="classes">
        <slot />
    </Link>
    <button v-else type="button" :class="classes">
        <slot />
    </button>
</template>
