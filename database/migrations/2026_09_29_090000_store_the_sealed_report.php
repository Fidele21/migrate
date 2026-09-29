<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keep the sealed report as a file, and sign that file.
 *
 * Until now a signature covered the report's content as the database held it,
 * and the download was re-rendered from the database each time it was asked
 * for. The consequence is that the file in somebody's hand was never the
 * bytes anyone signed - it merely resembled them. Nobody outside this
 * platform could check such a file, and nobody inside it could prove the
 * download matched the signature.
 *
 * So the Director's signature now freezes an artefact: the report is rendered
 * once, stored, and signed over its own bytes. Every later download serves
 * that stored file, and the detached signature can be verified against the
 * officer's certificate by anyone, with openssl and no access to this
 * platform at all. That is what makes the export answerable to somebody who
 * has no reason to trust us.
 *
 * sealed_hash already held the content hash and keeps that meaning. The
 * columns here are about the file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            /* Where the frozen file lives on the private disk. */
            $table->string('sealed_path')->nullable()->after('sealed_hash');

            /* SHA-256 of the file's bytes. Distinct from sealed_hash, which
               is a hash of the content as the database assembled it. */
            $table->string('sealed_file_hash', 64)->nullable()->after('sealed_path');

            $table->unsignedBigInteger('sealed_bytes')->nullable()->after('sealed_file_hash');

            /* 'html' today. A PDF carrying its own embedded signature would
               be another value here, and the verification page should not
               need changing to serve it. */
            $table->string('sealed_format', 12)->nullable()->after('sealed_bytes');

            /* The detached signature over those bytes, base64. Null where the
               sealing officer had no certificate: the file is still frozen
               and its hash still published, but only this platform vouches
               for it, and the verification page must say so. */
            $table->text('sealed_signature')->nullable()->after('sealed_format');

            $table->string('sealed_algorithm', 40)->nullable()->after('sealed_signature');

            $table->foreignId('sealed_by')->nullable()->after('sealed_algorithm')
                ->constrained('users')->nullOnDelete();

            $table->foreignId('sealed_certificate_id')->nullable()->after('sealed_by')
                ->constrained('user_certificates')->nullOnDelete();

            /* What a holder of the document quotes to verify it. Unguessable,
               so a sealed report is not published to anyone who can count -
               only to somebody holding the paper or the file. */
            $table->string('verify_token', 32)->nullable()->unique()->after('sealed_certificate_id');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sealed_by');
            $table->dropConstrainedForeignId('sealed_certificate_id');
            $table->dropUnique(['verify_token']);
            $table->dropColumn([
                'sealed_path', 'sealed_file_hash', 'sealed_bytes', 'sealed_format',
                'sealed_signature', 'sealed_algorithm', 'verify_token',
            ]);
        });
    }
};
