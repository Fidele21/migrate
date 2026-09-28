<?php

namespace App\Http\Controllers;

use App\Services\CertificateSigner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * A person's own account: their details, their signature and their
 * signing certificate.
 *
 * The signature is registered once by the officer themselves, never by
 * an administrator — a signature applied on someone's behalf would mean
 * nothing. It is then placed on reports they sign, above their name and
 * position.
 *
 * The certificate follows the same rule, and for a stronger reason: the
 * password that opens it is the officer's alone, is asked for again each
 * time they sign, and is never stored.
 */
class ProfileController extends Controller
{
    public function edit()
    {
        $user = auth()->user()->load('district');

        return view('profile.edit', [
            'user'        => $user,
            'certificate' => $user->activeCertificate(),
            /* Shown rather than left to be discovered: without it a correct
               password on a valid certificate is refused, and the refusal
               reads exactly like a wrong password. */
            'legacyFiles' => CertificateSigner::legacyFilesSupported(),
        ]);
    }

    public function update(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'name'            => ['required', 'string', 'max:120'],
            'position'        => ['nullable', 'string', 'max:120'],
            'phone'           => ['nullable', 'string', 'max:30'],
            'employee_number' => ['nullable', 'string', 'max:40'],
        ]);

        $user->fill($data)->save();

        return back()->with('status', 'Your details have been updated.');
    }

    /**
     * Register a signature, either drawn on screen or uploaded.
     *
     * Stored as PNG with transparency so it sits cleanly on a document.
     */
    public function storeSignature(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'signature_data' => ['nullable', 'string'],
            'signature_file' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:2048'],
        ]);

        if (! $request->filled('signature_data') && ! $request->hasFile('signature_file')) {
            return back()->withErrors(['signature' => 'Draw a signature or choose an image file.']);
        }

        if ($user->signature_path) {
            Storage::disk('public')->delete($user->signature_path);
        }

        if ($request->hasFile('signature_file')) {
            $path = $request->file('signature_file')->store('signatures', 'public');
        } else {
            $data = $request->input('signature_data');

            if (! preg_match('#^data:image/png;base64,#', $data)) {
                return back()->withErrors(['signature' => 'The drawn signature could not be read.']);
            }

            $binary = base64_decode(substr($data, strlen('data:image/png;base64,')), true);

            if ($binary === false || strlen($binary) < 200) {
                return back()->withErrors(['signature' => 'The signature appears to be empty.']);
            }

            $path = 'signatures/' . $user->id . '-' . now()->format('YmdHis') . '.png';
            Storage::disk('public')->put($path, $binary);
        }

        $user->forceFill([
            'signature_path'          => $path,
            'signature_registered_at' => now(),
        ])->save();

        return back()->with('status', 'Your signature has been registered.');
    }

    public function destroySignature(Request $request)
    {
        $user = $request->user();

        if ($user->signature_path) {
            Storage::disk('public')->delete($user->signature_path);
        }

        $user->forceFill([
            'signature_path'          => null,
            'signature_registered_at' => null,
        ])->save();

        return back()->with('status', 'Signature removed.');
    }

    /**
     * Register a signing certificate.
     *
     * The file is read once here to prove the password opens it and that
     * the certificate names this officer. Neither the password nor the
     * decrypted key is kept: only the certificate, and the bundle as it
     * arrived, still sealed by the password.
     */
    public function storeCertificate(Request $request, CertificateSigner $signer)
    {
        $request->validate([
            /* Windows offers .pfx, everywhere else tends to say .p12.
               Mime detection on these is unreliable, so the extension is
               the check and openssl is the real judge. */
            'certificate_file'     => ['required', 'file', 'max:512'],
            'certificate_password' => ['required', 'string'],
        ], [
            'certificate_file.max' => 'A certificate file should be a few kilobytes. That one is too large.',
        ]);

        $file      = $request->file('certificate_file');
        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, ['p12', 'pfx'], true)) {
            return back()->withErrors([
                'certificate_file' => 'Choose your .p12 or .pfx certificate file.',
            ]);
        }

        $certificate = $signer->register(
            $request->user(),
            (string) file_get_contents($file->getRealPath()),
            $request->input('certificate_password')
        );

        return back()->with('status',
            'Certificate registered, issued to ' . $certificate->subject_name
            . ' and valid until ' . $certificate->valid_to?->format('j M Y') . '.');
    }

    /**
     * Withdraw the certificate.
     *
     * Marked rather than deleted: signatures already made with it have to
     * stay verifiable, and destroying the certificate would destroy the
     * proof along with it.
     */
    public function destroyCertificate(Request $request)
    {
        $certificate = $request->user()->activeCertificate();

        if (! $certificate) {
            return back()->withErrors(['certificate' => 'There is no certificate to withdraw.']);
        }

        $certificate->update([
            'revoked_at'     => now(),
            'revoked_reason' => 'Withdrawn by the holder.',
        ]);

        return back()->with('status',
            'Certificate withdrawn. Signatures already made with it remain verifiable.');
    }
}
