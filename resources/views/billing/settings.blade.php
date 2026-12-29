<x-layout>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center">Impostazioni fatturazione <x-billing.help topic="impostazioni" /></h1>
            </div>
            @if (auth()->user()->canEditInvoices())
                <div class="col-12 col-lg-8 my-3">
                    <livewire:billing-settings-form></livewire:billing-settings-form>
                </div>
            @endif
            @if (auth()->user()->canEditTreasury())
                <div class="col-12 col-lg-8 my-3">
                    <livewire:bank-accounts-manager></livewire:bank-accounts-manager>
                </div>
                <div class="col-12 col-lg-8 my-3">
                    <livewire:late-interest-rates-manager></livewire:late-interest-rates-manager>
                </div>
                <div class="col-12 col-lg-8 my-3">
                    <livewire:expense-categories-manager></livewire:expense-categories-manager>
                </div>
            @endif
            @if (auth()->user()->canBackupBilling())
                <div class="col-12 col-lg-8 my-3" id="copia">
                    <livewire:billing-backup></livewire:billing-backup>
                </div>
            @endif
        </div>
    </div>
</x-layout>
