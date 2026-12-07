// Sticky timesheet header. The element only sticks when its CSS says so (tall
// enough windows), so every measurement checks the computed position first.
// - `stuck` turns on the divider once the header has left its resting place.
// - --timesheet-header-h lets a second sticky row (the Week table's thead) sit under it.
// - scroll-padding-top keeps focused or scrolled-to elements clear of the header.
export function stickyHeader(extraSelector = null) {
    return {
        stuck: false,
        sentinelVisible: true,

        init() {
            const sentinel = this.$el.previousElementSibling;
            this.io = new IntersectionObserver(([entry]) => {
                this.sentinelVisible = entry.isIntersecting;
                this.measure();
            });
            this.io.observe(sentinel);

            this.measure = this.measure.bind(this);
            this.ro = new ResizeObserver(this.measure);
            this.ro.observe(this.$el);
            window.addEventListener('resize', this.measure);
            this.measure();
        },

        destroy() {
            this.io?.disconnect();
            this.ro?.disconnect();
            window.removeEventListener('resize', this.measure);
            document.documentElement.style.removeProperty('--timesheet-header-h');
            document.documentElement.style.scrollPaddingTop = '';
        },

        isSticky(el) {
            return el !== null && getComputedStyle(el).position === 'sticky';
        },

        measure() {
            const header = this.isSticky(this.$el) ? this.$el.offsetHeight : 0;
            const extra = extraSelector ? document.querySelector(extraSelector) : null;
            const extraHeight = this.isSticky(extra) ? extra.offsetHeight : 0;
            const root = document.documentElement;

            this.stuck = header > 0 && ! this.sentinelVisible;

            root.style.setProperty('--timesheet-header-h', `${header}px`);
            root.style.scrollPaddingTop = header + extraHeight > 0 ? `${header + extraHeight + 8}px` : '';
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('stickyHeader', stickyHeader);
});
