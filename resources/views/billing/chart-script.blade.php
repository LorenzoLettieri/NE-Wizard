{{-- Grafici della Fatturazione. Stessa versione fissata del Report Operatori: un aggiornamento va provato, non subito in produzione --}}
<script src="https://cdn.jsdelivr.net/npm/apexcharts@8.5.0/dist/apexcharts.min.js"></script>
<script>
    // Due serie al massimo, distinguibili anche con daltonismo; ogni tema ha i suoi toni
    const BILLING_CHART_COLORS = { light: ['#257de0', '#f47230'], dark: ['#338ced', '#e76624'] };

    // config: { type: 'bar'|'line', categories: [], series: [{ name, data }], label }
    window.billingChart = (config) => ({
        chart: null,
        observer: null,

        init() {
            // Senza CDN restano le tabelle sotto il grafico, che hanno gli stessi dati
            if (!window.ApexCharts) {
                return;
            }

            this.draw();
            this.observer = new MutationObserver(() => this.draw());
            this.observer.observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });
        },

        draw() {
            const root = document.documentElement;
            const mode = root.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
            const css = getComputedStyle(root);
            const muted = css.getPropertyValue('--bs-secondary-color').trim();
            const euro = (value, digits = 2) => value === null || value === undefined ? '-' : `${Number(value).toLocaleString('it-IT', { useGrouping: 'always', minimumFractionDigits: digits, maximumFractionDigits: digits })}\u00a0€`;
            const isLine = config.type === 'line';

            // Con il viewBox la stampa può adattare il disegno al foglio invece di tagliarlo
            const fit = () => {
                const svg = this.$refs.canvas.querySelector('svg.apexcharts-svg');
                svg?.setAttribute('viewBox', `0 0 ${parseFloat(svg.getAttribute('width'))} ${parseFloat(svg.getAttribute('height'))}`);
            };

            this.chart?.destroy();
            this.chart = new ApexCharts(this.$refs.canvas, {
                chart: { events: { mounted: fit, updated: fit }, type: isLine ? 'line' : 'bar', height: 300, toolbar: { show: false }, zoom: { enabled: false }, background: 'transparent', fontFamily: 'inherit', animations: { enabled: false } },
                theme: { mode },
                colors: BILLING_CHART_COLORS[mode],
                series: config.series,
                plotOptions: { bar: { columnWidth: '55%', borderRadius: 4, borderRadiusApplication: 'end' } },
                stroke: isLine ? { width: 2, curve: 'stepline', lineCap: 'round' } : { show: true, width: 2, colors: ['transparent'] },
                dataLabels: { enabled: false },
                legend: { show: config.series.length > 1, position: 'top', horizontalAlign: 'left', labels: { colors: css.getPropertyValue('--bs-body-color').trim() } },
                grid: { borderColor: css.getPropertyValue('--bs-border-color').trim(), strokeDashArray: 0 },
                xaxis: { categories: config.categories, tickAmount: isLine ? 8 : undefined, labels: { rotate: 0, hideOverlappingLabels: true, style: { colors: muted } }, axisTicks: { show: false }, tooltip: { enabled: false } },
                yaxis: { labels: { style: { colors: muted }, formatter: (value) => euro(value, 0) } },
                annotations: config.zeroLine ? { yaxis: [{ y: 0, borderColor: muted, strokeDashArray: 4 }] } : {},
                tooltip: { shared: true, intersect: false, theme: mode, y: { formatter: (value) => euro(value) } },
            });
            this.chart.render();
        },

        destroy() {
            this.observer?.disconnect();
            this.chart?.destroy();
        },
    });
</script>
