<?php

use App\Livewire\EmailTemplateTester;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Response;

// Route::get('/', function () {
//     return view('welcome');
// });
Route::get('/', function () {
    return redirect('/admin');
});

Route::get('/download-export/{filename}', function (string $filename) {
    $path = storage_path('app/private/exports/' . $filename);

    abort_unless(file_exists($path), 404);

    return response()->download($path, request('display') ?? $filename)->deleteFileAfterSend(false);
})->middleware('signed')->name('exports.download');

Route::get('/tt/email/{key}/{modelId}', EmailTemplateTester::class)
    ->name('template_test_email');

Route::middleware(['web', 'auth'])->get('/tt/pdf/{modelclass}/{templateKey}/{modelId}', \App\Livewire\PdfTemplateTester::class)
    ->name('template_test_pdf');

// Schémas d'états des fiches facture et devis, demandés par le navigateur : avec la session, donc ici et non dans api.php.
Route::prefix('api/states')->name('api.states.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\StatesAnalysisController::class, 'index'])->name('index');
    Route::get('/statistics', [\App\Http\Controllers\Api\StatesAnalysisController::class, 'statistics'])->name('statistics');
    Route::get('/{model}', [\App\Http\Controllers\Api\StatesAnalysisController::class, 'show'])->name('show');
    Route::get('/{model}/states', [\App\Http\Controllers\Api\StatesAnalysisController::class, 'states'])->name('states');
    Route::get('/{model}/transitions', [\App\Http\Controllers\Api\StatesAnalysisController::class, 'transitions'])->name('transitions');
    Route::get('/{model}/mermaid-json', [\App\Http\Controllers\Api\StatesAnalysisController::class, 'mermaidJson'])->name('mermaid-json');
    Route::get('/{model}/{id}/mermaid-json-from-trait', [\App\Http\Controllers\Api\StatesAnalysisController::class, 'mermaidJsonFromTrait'])->name('mermaid-json-from-trait');
    Route::post('/{model}/generate-docs', [\App\Http\Controllers\Api\StatesAnalysisController::class, 'generateDocs'])->name('generate-docs');
});
