<?php

namespace App\Livewire\Concerns;

use App\Support\Billing\BillingTab;

/**
 * Messaggio in cima alla scheda della Fatturazione, anche quando un'azione porta su un'altra scheda.
 */
trait ShowsNotice
{
    public ?string $notice = null;

    public bool $noticeIsError = false;

    public function mountShowsNotice(): void
    {
        [$this->notice, $this->noticeIsError] = session('billing.notice', [null, false]);
    }

    protected function say(string $text): void
    {
        $this->notice = $text;
        $this->noticeIsError = false;
    }

    protected function complain(string $text): void
    {
        $this->notice = $text;
        $this->noticeIsError = true;
    }

    /** Passa a un'altra scheda, che mostra il messaggio */
    protected function goTo(BillingTab $tab, string $notice, bool $isError = false): void
    {
        session()->flash('billing.notice', [$notice, $isError]);
        $this->redirect($tab->url());
    }
}
