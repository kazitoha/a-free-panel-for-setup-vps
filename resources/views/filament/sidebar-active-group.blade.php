<script>
    (() => {
        const collapsedGroupsKey = 'filament:sidebar:collapsed_groups';
        const preferencesMigrationKey = 'panel:sidebar:group-preferences:v3';
        const defaultCollapsedGroups = ['Server', 'Maintenance', 'Security', 'Settings'];

        /**
         * Existing browsers already stored an empty collapsed list for the old
         * flat sidebar, which would override the new collapsed defaults. Apply
         * the defaults once, then leave the user's own toggles alone.
         */
        if (! localStorage.getItem(preferencesMigrationKey)) {
            const storedGroups = JSON.parse(localStorage.getItem(collapsedGroupsKey) ?? 'null');

            if (Array.isArray(storedGroups) && storedGroups.length === 0) {
                localStorage.setItem(collapsedGroupsKey, JSON.stringify(defaultCollapsedGroups));

                const sidebar = window.Alpine?.store('sidebar');

                if (sidebar) {
                    sidebar.collapsedGroups = [...defaultCollapsedGroups];
                }
            }

            localStorage.setItem(preferencesMigrationKey, '1');
        }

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
