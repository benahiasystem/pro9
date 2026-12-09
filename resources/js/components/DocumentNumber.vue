<template>
    <button type="button" class="document-number" @click="$emit('click')">
        <slot></slot>
    </button>
</template>

<style scoped src="../../sass/components/document-number.css"></style>
