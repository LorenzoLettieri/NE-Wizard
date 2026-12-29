{{-- Dati e funzione che servono a x-billing.link-select --}}
<script>
    window.billingLinks ??= (choices) => ({
        linkChoices: choices,
        fillLinks(select, side) {
            const present = new Set([...select.options].map((option) => option.value));

            for (const [value, text] of Object.entries(this.linkChoices[side])) {
                if (!present.has(value)) {
                    select.add(new Option(text, value));
                }
            }
        },
    });
</script>
