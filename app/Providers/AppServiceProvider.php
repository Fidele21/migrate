<?php

namespace App\Providers;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
      /* The topbar's My Box button carries one badge per reason it might
           need a visit - a report owed a signature, a letter sent back
           for revision, work assigned that is not yet done - rather than
           one number that says only "something" without saying what.
           Each is kept cheap: every filter here runs over a list that is
           already short by its own nature. */
        View::composer('layouts.app', function ($view) {
            $user = auth()->user();

            $view->with('signaturesDue', $user
                ? \App\Models\Document::where('type', 'report')
                    ->where('signature_stage', 'pending_signatures')
                    ->whereNull('sealed_at')
                    ->with('inspection.team', 'signatures')
                    ->get()
                    ->filter(fn ($d) => $d->awaitingSignatureFrom($user))
                    ->count()
                : 0);

            $view->with('lettersToRevise', $user && \Schema::hasTable('documents')
                ? \App\Models\Document::where('created_by', $user->id)
                    ->where('status', \App\Models\Document::RETURNED)
                    ->count()
                : 0);

            $view->with('assignmentsDue', $user && \Schema::hasTable('assignments')
                ? \App\Http\Controllers\AssignmentController::openCountFor($user)
                : 0);

            $view->with('appealsToRespond', $user && \Schema::hasTable('fine_appeals')
                ? \App\Models\FineAppeal::where('status', \App\Models\FineAppeal::OPEN)
                    ->whereNull('response_document_id')
                    ->get()
                    ->filter(fn ($a) => $a->mayBeDraftedBy($user))
                    ->count()
                : 0);
        });
    }
}
