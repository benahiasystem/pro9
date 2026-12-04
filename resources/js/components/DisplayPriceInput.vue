<template>
    <el-input
        v-bind="$attrs"
        v-on="inputListeners"
        :value="focused ? value : (displayValue ?? displayUnitPrice(value))"
    >
        <template v-for="name in Object.keys($slots)" v-slot:[name]><slot :name="name" /></template>
    </el-input>
</template>

<script>
export default {
    inheritAttrs: false,
    props: ['value', 'displayValue'],
    data() {
        return { focused: false }
    },
    computed: {
        inputListeners() {
            return {
                ...this.$listeners,
                focus: this.onFocus,
                blur: this.onBlur,
            }
        },
    },
    methods: {
        onFocus(event) {
            this.focused = true
            this.$nextTick(() => this.$emit('focus', event))
        },
        onBlur(event) {
            this.focused = false
            this.$emit('blur', event)
        },
    },
}
</script>
