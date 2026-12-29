@php
    use App\Livewire\Billing\TransfersTab;
@endphp
<div x-data="billingReceipts(@js($canEdit))" x-on:drop.window="read([...$event.dataTransfer.files])">
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />
    <p class="notice" role="status" x-show="reading" x-text="reading" x-cloak></p>

    <div class="segmented" role="group" aria-label="Vista" style="margin-bottom: 18px">
        @foreach (TransfersTab::VIEWS as $key => $label)
            <button type="button" wire:click="show('{{ $key }}')" aria-pressed="{{ $view === $key ? 'true' : 'false' }}">{{ $label }}</button>
        @endforeach
    </div>

    @if ($view === 'elenco')
        @include('livewire.billing.transfers-list')
    @else
        @include('livewire.billing.transfers-people')
    @endif

    @assets
        @include('billing.pdf-reader')
        <script>
            window.billingReceipts = (canEdit) => ({
                reading: '',

                async read(files) {
                    if (!files.length || !canEdit || this.$wire.form) {
                        return;
                    }

                    const pdfs = files.filter((file) => /\.pdf$/i.test(file.name));

                    if (!pdfs.length) {
                        await this.$wire.fail('Serve la ricevuta in PDF.');
                        return;
                    }

                    const texts = [];

                    try {
                        for (const [index, file] of pdfs.entries()) {
                            this.reading = `Leggo ${file.name}…`;

                            try {
                                texts.push({ words: await window.billingReadPdf(file) });
                            } catch (error) {
                                texts.push({ error: error.message });
                            }

                            await new Promise((resolve, reject) => this.$wire.upload(`pdfs.${index}`, file, resolve, () => reject(new Error(`${file.name}: caricamento non riuscito.`))));
                        }

                        await this.$wire.read(texts);
                    } catch (error) {
                        await this.$wire.fail(error.message);
                    } finally {
                        this.reading = '';
                    }
                },
            });
        </script>
    @endassets
</div>
