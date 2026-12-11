<script>
    (() => {
        /**
         * A group that is collapsed by default must never hide the page the
         * user is currently on, so expand the group that contains the active
         * nav item after Alpine boots and after every Livewire navigation.
         */
        const expandActiveGroups = () => {
            const sidebar = window.Alpine?.store('sidebar');

            if (! sidebar) {
                return;
            }

            document.querySelectorAll('.fi-sidebar-group.fi-active').forEach((group) => {
                const label = group.dataset.groupLabel;

                if (label && sidebar.groupIsCollapsed(label)) {
                    sidebar.toggleCollapsedGroup(label);
                }
            });
        };

        document.addEventListener('alpine:initialized', expandActiveGroups);
        document.addEventListener('livewire:navigated', expandActiveGroups);

        if (window.Alpine) {
            expandActiveGroups();
        }
    })();
</script>
