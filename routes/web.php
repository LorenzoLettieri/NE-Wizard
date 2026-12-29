<?php

use App\Http\Controllers\Admin\OperatorWorkspaceController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ChunkedMediaUploadController;
use App\Http\Controllers\DecommissioningController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\LookupController;
use App\Http\Controllers\MediaDownloadController;
use App\Http\Controllers\OperatorController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TreasuryController;
use App\Http\Controllers\UsersController;
use App\Http\Controllers\WorkController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->name('welcome');

Route::middleware(['auth'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'index'])->name('profile');
    Route::post('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('/media/{media}/download', MediaDownloadController::class)->name('media.download');
    Route::post('/media/uploads/process', [ChunkedMediaUploadController::class, 'process'])->name('media.uploads.process');
    Route::patch('/media/uploads/process/{session}', [ChunkedMediaUploadController::class, 'patch'])->name('media.uploads.patch');
    Route::match(['HEAD'], '/media/uploads/process/{session}', [ChunkedMediaUploadController::class, 'head'])->name('media.uploads.head');
    Route::delete('/media/uploads/revert', [ChunkedMediaUploadController::class, 'revert'])->name('media.uploads.revert');
    Route::get('/lookups/{type}', LookupController::class)
        ->whereIn('type', array_keys(LookupController::SOURCES))
        ->middleware('throttle:240,1')
        ->name('lookups.show');
});

// Super admin: gestione utenti e ruoli. Restano legati al ruolo, non a un permesso assegnabile,
// così nessun ruolo personalizzato può darsi altri permessi.
Route::middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/users/accounts/table', [UsersController::class, 'accountsTable'])->name('accounts-table');
    Route::get('/users/create', [UsersController::class, 'create'])->name('addUser');
    Route::post('/users/store', [UsersController::class, 'store'])->name('registerUser');
    Route::get('/users/edit/{id}', [UsersController::class, 'edit'])->name('editUser');
    Route::put('/users/update/{id}', [UsersController::class, 'update'])->name('updateUser');
    Route::view('/admin/roles', 'admin.roles.index')->name('admin.roles');
});

Route::middleware(['auth', 'permission:timesheets.manage'])->group(function () {
    Route::get('/timesheets/dashboard', [\App\Http\Controllers\AdminTimesheetController::class, 'index'])->name('admin.timesheets');
    Route::get('/admin/timesheets/export', [\App\Http\Controllers\AdminTimesheetController::class, 'export'])->name('admin.timesheets.export');
});

Route::middleware(['auth', 'permission:settings.base-tables|settings.rates'])->group(function () {
    Route::get('/admin/base-tables', [\App\Http\Controllers\Admin\BaseTablesController::class, 'index'])->name('admin.base-tables');
});

Route::middleware(['auth', 'permission:operators.workspace'])->group(function () {
    Route::get('/admin/operators/{user}/view', [OperatorWorkspaceController::class, 'show'])->name('admin.operator-workspace');
});

Route::middleware(['auth', 'permission:reports.operators'])->group(function () {
    Route::get('/users/table', [UsersController::class, 'index'])->name('users-table');
    Route::view('/reports/operators', 'reports.operators')->name('reports.operators');
});

// Lavorazioni
Route::middleware(['auth', 'permission:works.view.all'])->group(function () {
    Route::get('/works/table', [WorkController::class, 'index'])->name('works-table');
    Route::get('/works/edit/{id}', [WorkController::class, 'edit'])->name('editWork');
    Route::delete('/works/delete/{work}', [WorkController::class, 'delete'])->name('deleteWork');
    Route::get('/exports/works', [WorkController::class, 'download'])->name('exports.works')->middleware('permission:works.export');
});

Route::middleware(['auth', 'permission:works.create'])->group(function () {
    Route::get('/works/create', [WorkController::class, 'create'])->name('addWork');
});

Route::middleware(['auth', 'permission:works.operate'])->group(function () {
    Route::get('/operator/table', [OperatorController::class, 'index'])->name('operator-table');
});

Route::middleware(['auth', 'permission:timesheets.clock'])->group(function () {
    Route::get('/operator/timesheet', [\App\Http\Controllers\OperatorTimesheetController::class, 'index'])->name('operator-timesheet');
});

// GBX
Route::middleware(['auth', 'permission:gbx.access'])->group(function () {
    Route::get('/gbxes/table', [\App\Http\Controllers\GbxController::class, 'index'])->name('gbxes-table');
    Route::get('/gbxes/create', [\App\Http\Controllers\GbxController::class, 'create'])->name('addGbx')->middleware('permission:gbx.create');
    Route::delete('/gbxes/delete/{gbx}', [\App\Http\Controllers\GbxController::class, 'delete'])->name('deleteGbx');
    Route::get('/exports/gbxes', [\App\Http\Controllers\GbxController::class, 'download'])->name('exports.gbxes')->middleware('permission:gbx.export');
});

// Permessi Ente
Route::middleware(['auth', 'permission:permessi.access'])->group(function () {
    Route::get('/permessi-ente/table', [\App\Http\Controllers\PermessoEnteController::class, 'index'])->name('permessi-ente.table');
    Route::get('/permessi-ente/create', [\App\Http\Controllers\PermessoEnteController::class, 'create'])->name('addPermesso')->middleware('permission:permessi.create');
    Route::get('/permessi-ente/edit/{id}', [\App\Http\Controllers\PermessoEnteController::class, 'edit'])->name('editPermesso');
    Route::delete('/permessi-ente/delete/{permesso}', [\App\Http\Controllers\PermessoEnteController::class, 'delete'])->name('deletePermesso');
    Route::get('/exports/permessi-ente', [\App\Http\Controllers\PermessoEnteController::class, 'download'])->name('exports.permessi-ente')->middleware('permission:permessi.export');
});

// Decommissioning
Route::middleware(['auth', 'permission:deco.access'])->group(function () {
    Route::get('/decommissionings/table', [DecommissioningController::class, 'index'])->name('decommissionings.table');
    Route::get('/decommissionings/create', [DecommissioningController::class, 'create'])->name('addDecommissioning')->middleware('permission:deco.create');
    Route::get('/decommissionings/import', [DecommissioningController::class, 'import'])->name('decommissionings.import');
    Route::get('/decommissionings/edit/{id}', [DecommissioningController::class, 'edit'])->name('editDecommissioning');
    Route::delete('/decommissionings/delete/{decommissioning}', [DecommissioningController::class, 'delete'])->name('deleteDecommissioning');
    Route::get('/exports/decommissionings', [DecommissioningController::class, 'download'])->name('exports.decommissionings')->middleware('permission:deco.export');
});

// Fatturazione
Route::middleware(['auth', 'permission:fatture.access'])->group(function () {
    Route::get('/fatture/table', [InvoiceController::class, 'index'])->name('fatture.table');
    Route::get('/fatture/create', [InvoiceController::class, 'create'])->name('fatture.create')->middleware('permission:fatture.edit');
    Route::get('/fatture/edit/{invoice}', [InvoiceController::class, 'edit'])->name('fatture.edit')->middleware('permission:fatture.edit');
    Route::delete('/fatture/delete/{invoice}', [InvoiceController::class, 'delete'])->name('fatture.delete')->middleware('permission:fatture.delete');
    Route::get('/fatture/import', [InvoiceController::class, 'import'])->name('fatture.import');
    Route::get('/exports/fatture', [InvoiceController::class, 'download'])->name('exports.fatture')->middleware('permission:fatture.export');
    Route::view('/reports/fatturato', 'reports.revenue')->name('reports.fatturato');
    Route::get('/fatture/scadenze', [InvoiceController::class, 'dues'])->name('fatture.scadenze');
    Route::get('/fatture/contatti', [BillingController::class, 'contacts'])->name('fatture.contatti');
    Route::delete('/fatture/contatti/{contact}', [BillingController::class, 'deleteContact'])->name('fatture.contatti.delete')->middleware('permission:fatture.delete');
    Route::view('/fatture/guida', 'billing.guide')->name('fatture.guida');
    Route::get('/fatture/copia', [BillingController::class, 'downloadBackup'])->name('fatture.copia');
    Route::get('/fatture/impostazioni', [BillingController::class, 'settings'])->name('fatture.impostazioni')->middleware('permission:fatture.edit|tesoreria.edit');
});

// Tesoreria: i movimenti bancari mostrano anche gli stipendi, quindi serve un permesso a parte
Route::middleware(['auth', 'permission:fatture.access', 'permission:tesoreria.access'])->group(function () {
    Route::get('/tesoreria/movimenti', [TreasuryController::class, 'transactions'])->name('tesoreria.movimenti');
    Route::get('/tesoreria/import', [TreasuryController::class, 'import'])->name('tesoreria.import')->middleware('permission:tesoreria.edit');
    Route::view('/tesoreria/previsione', 'treasury.forecast')->name('tesoreria.previsione');
    Route::view('/reports/tesoreria', 'reports.treasury')->name('reports.tesoreria');
    Route::view('/reports/clienti-fornitori', 'reports.parties')->name('reports.clienti-fornitori');
    Route::view('/reports/prelievo-soci', 'reports.owners-withdrawal')->name('reports.prelievo-soci')->middleware('permission:tesoreria.soci');
    Route::get('/tesoreria/bonifici', [TreasuryController::class, 'transfers'])->name('tesoreria.bonifici');
    Route::view('/tesoreria/bonifici/import', 'treasury.transfer-receipts')->name('tesoreria.bonifici.import')->middleware('permission:tesoreria.edit');
    Route::get('/tesoreria/bonifici/create', [TreasuryController::class, 'createTransfer'])->name('tesoreria.bonifici.create')->middleware('permission:tesoreria.edit');
    Route::get('/tesoreria/bonifici/edit/{transfer}', [TreasuryController::class, 'editTransfer'])->name('tesoreria.bonifici.edit')->middleware('permission:tesoreria.edit');
    Route::delete('/tesoreria/bonifici/{transfer}', [TreasuryController::class, 'deleteTransfer'])->name('tesoreria.bonifici.delete')->middleware('permission:tesoreria.edit');
});

// Il report mostra i totali pagati/da pagare: serve anche la visione della contabilità
Route::middleware(['auth', 'permission:deco.report', 'permission:deco.finance.view'])->group(function () {
    Route::view('/reports/decommissioning', 'reports.decommissioning')->name('reports.decommissioning');
});
