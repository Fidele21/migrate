<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * A register loaded by mistake has to be removable, file and all.
 *
 * create_fine_imports said it at the time: "A batch loaded wrongly has to
 * be identifiable to be undone. Picking rows out by hand afterwards is not
 * a recovery plan." The batch was identifiable, but there was no way to
 * undo it - so a sheet loaded twice, or loaded with its Fines column empty,
 * left hundreds of rows to be removed one at a time.
 *
 * Deleting the rows is not quite the whole job. The uploaded spreadsheet is
 * kept on the private disk, and it names owners, their parcels and what they
 * were accused of. Nothing recorded where it was put, so it could not be
 * deleted with the batch it created. The path is recorded from now on, and
 * the files already on disk are matched back to their batch by the
 * fingerprint fine_imports has stored all along.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fine_imports', function (Blueprint $table) {
            $table->string('stored_path')->nullable()->after('file_hash');
        });

        /* Registers loaded before this migration: the hash is already on the
           batch, so the file that produced it can be found by hashing what is
           on the disk. A handful of files, hashed once. */
        $batches = DB::table('fine_imports')->pluck('file_hash', 'id');

        if ($batches->isEmpty()) {
            return;
        }

        $disk = Storage::disk('local');

        foreach ($disk->files('fine-registers') as $path) {
            $hash = hash_file('sha256', $disk->path($path));

            foreach ($batches as $id => $fileHash) {
                if ($fileHash === $hash) {
                    DB::table('fine_imports')->where('id', $id)->update(['stored_path' => $path]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('fine_imports', function (Blueprint $table) {
            $table->dropColumn('stored_path');
        });
    }
};
