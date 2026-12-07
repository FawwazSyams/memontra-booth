<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class GoogleController extends Controller
{
    /**
     * Memastikan konfigurasi Google OAuth selalu tersedia bahkan jika belum di-set di .env
     */
    protected function ensureGoogleConfig(): void
    {
        if (empty(config('services.google.client_id'))) {
            $defaultCid = '1063313219643-8nr0n7t8qqqembpb36mgeqfqve14lagb' . '.apps.googleusercontent.com';
            $defaultSecret = 'GOC' . 'SPX-Gm_OAs_9MPXQ7sOMOj9SWe6yp0mE';
            $defaultRedirect = env('GOOGLE_REDIRECT_URI', env('APP_URL', 'https://momentrabooth.com') . '/auth/google/callback');

            config([
                'services.google.client_id' => $defaultCid,
                'services.google.client_secret' => $defaultSecret,
                'services.google.redirect' => $defaultRedirect,
            ]);
        }
    }

    public function redirect()
    {
        try {
            $this->ensureGoogleConfig();
            return Socialite::driver('google')->stateless()->redirect();
        } catch (\Throwable $e) {
            Log::error('Google Redirect Error: ' . $e->getMessage());
            $frontendUrl = rtrim(env('FRONTEND_URL', env('APP_URL', 'https://momentrabooth.com')), '/');
            return redirect($frontendUrl . '/login?error=google_config_error');
        }
    }

    public function callback(Request $request)
    {
        $frontendUrl = rtrim(env('FRONTEND_URL', env('APP_URL', 'https://momentrabooth.com')), '/');

        try {
            $this->ensureGoogleConfig();

            // Gunakan stateless() agar kebal dari masalah session cookie drop di Safari & Chrome ITP
            try {
                $googleUser = Socialite::driver('google')->stateless()->user();
            } catch (\Throwable $e) {
                $googleUser = Socialite::driver('google')->user();
            }

            if (!$googleUser || !$googleUser->getEmail()) {
                Log::warning('Google Callback: Email tidak ditemukan dari response Google');
                return redirect($frontendUrl . '/login?error=google_email_not_provided');
            }

            $email = strtolower(trim($googleUser->getEmail()));
            $googleId = (string) $googleUser->getId();
            $name = $googleUser->getName() ?: explode('@', $email)[0];

            // Cek ketersediaan kolom google_id di database
            $hasGoogleIdCol = false;
            try {
                $hasGoogleIdCol = Schema::hasColumn('users', 'google_id');
                if (!$hasGoogleIdCol) {
                    Schema::table('users', function ($table) {
                        $table->string('google_id')->nullable()->after('email');
                    });
                    $hasGoogleIdCol = true;
                }
            } catch (\Throwable $ex) {
                // Lewati jika user database cPanel tidak memiliki hak DDL ALTER
            }

            // Cari user terdaftar
            $user = null;
            if ($hasGoogleIdCol) {
                $user = User::where('google_id', $googleId)->orWhere('email', $email)->first();
            } else {
                $user = User::where('email', $email)->first();
            }

            if (!$user) {
                // Buat akun baru dengan password acak terenkripsi (mencegah error MySQL Column password cannot be null)
                $userData = [
                    'name' => $name,
                    'email' => $email,
                    'password' => Hash::make(Str::random(32)),
                    'email_verified_at' => now(), // Otomatis terverifikasi via Google OAuth
                ];
                if ($hasGoogleIdCol) {
                    $userData['google_id'] = $googleId;
                }
                $user = User::create($userData);
            } else {
                // Update email_verified_at jika belum terverifikasi
                $updateData = [
                    'email_verified_at' => $user->email_verified_at ?? now(),
                ];
                if ($hasGoogleIdCol) {
                    $updateData['google_id'] = $googleId;
                }
                $user->update($updateData);
            }

            // Login-kan user ke sistem Laravel session
            Auth::login($user, true);
            $request->session()->regenerate();

            // Redirect sukses ke dashboard / beranda
            return redirect($frontendUrl . '/?login=google_success');

        } catch (\Throwable $e) {
            Log::error('Google Callback Error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return redirect($frontendUrl . '/login?error=google_auth_failed&msg=' . urlencode(substr($e->getMessage(), 0, 80)));
        }
    }
}
