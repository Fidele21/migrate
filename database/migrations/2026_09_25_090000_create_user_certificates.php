<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Signing certificates, and the signatures made with them.
 *
 * A registered signature image says who is meant to have signed. A
 * certificate proves it: the holder's private key signs the document hash,
 * and the certificate binds that key to a named person. Verification needs
 * no secret at all, so a signature can be checked by anyone afterwards -
 * an auditor, or a court - rather than only by this application.
 *
 * The bundle column holds the PKCS#12 file the holder registered. It is
 * encrypted twice over: once by the password only the holder knows, and
 * again by the application key, which lives in the environment rather than
 * the database. A stolen database therefore yields nothing usable, and the
 * password itself is never stored anywhere at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            /* Read from the certificate rather than typed, so the record
               cannot disagree with the credential it describes. */
            $table->string('subject_name', 200);
            $table->string('subject_email', 180)->nullable();
            $table->string('issuer_name', 200);
            $table->string('serial_number', 80);

            /* Identifies this exact certificate. Unique, so the same
               credential cannot be registered twice or claimed by a
               second account. */
            $table->string('fingerprint', 64)->unique();

            $table->text('certificate_pem');     // public half - safe in the clear
            $table->text('bundle');              // PKCS#12, encrypted at rest

            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_to')->nullable();

            $table->timestamp('registered_at');
            /* Withdrawn rather than deleted: signatures already made with
               it must remain verifiable. */
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 200)->nullable();

            $table->timestamps();

            $table->index(['user_id', 'revoked_at']);
        });

        Schema::table('document_signatures', function (Blueprint $table) {
            /* Null for the signatures already in the register, which were
               made with a registered image and have no certificate behind
               them. Those stay exactly as they are. */
            $table->foreignId('certificate_id')->nullable()->after('signer_id')
                  ->constrained('user_certificates')->nullOnDelete();

            $table->text('signature_value')->nullable()->after('signature_path');
            $table->string('signature_algorithm', 20)->nullable()->after('signature_value');
        });
    }

    public function down(): void
    {
        Schema::table('document_signatures', function (Blueprint $table) {
            $table->dropConstrainedForeignId('certificate_id');
            $table->dropColumn(['signature_value', 'signature_algorithm']);
        });

        Schema::dropIfExists('user_certificates');
    }
};
