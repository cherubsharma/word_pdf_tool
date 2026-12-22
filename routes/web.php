<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\HomeController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\DocumentConversionController;
use App\Http\Controllers\ImageToPdfController;
use App\Http\Controllers\Owner\AnalyticsController;
use App\Http\Controllers\Owner\ApplicationSettingController;
use App\Http\Controllers\Owner\ConversionHistoryController;
use App\Http\Controllers\Owner\ProfileController;
use App\Http\Controllers\Owner\UserManagementController;
use App\Http\Controllers\OwnerDashboardController;
use App\Http\Controllers\PdfToWordController;
use App\Http\Controllers\QrTrackingController;
use App\Http\Controllers\UserConversionHistoryController;
use App\Http\Controllers\UserDashboardController;
use App\Http\Controllers\UserProfileController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// QR Code Generator entry point. Serves both audiences: authenticated users go
// to the QR tab; guests are sent to login (the intended URL is stored so they
// come back here, and then to the tab, after signing in).
Route::get('/qr-generator', function () {
    if (Auth::check()) {
        return redirect(url('/') . '#qr-generator');
    }

    return redirect()->guest(route('login'))
        ->with('status', 'Please log in to access the QR Code Generator.');
})->name('qr.generator');

// ── Authentication ─────────────────────────────────────────────────────────────
// Guest-only pages (registration + login). The 'guest' middleware redirects
// already-authenticated users away from these pages.
Route::middleware('guest')->group(function () {
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store']);

    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store']);
});

// Authenticated-only. The `active` middleware logs out any account that was
// deactivated mid-session (it exempts the logout/login routes itself to avoid
// a redirect loop). Converter routes live OUTSIDE this group and stay public.
Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    // Role-specific dashboards. Authorization is enforced server-side by the
    // Spatie role middleware (not by hiding links). A user hitting the owner
    // dashboard gets a 403; an owner hitting the user dashboard gets a 403.
    Route::get('/owner/dashboard', OwnerDashboardController::class)
        ->middleware('role:owner')
        ->name('owner.dashboard');

    Route::get('/user/dashboard', UserDashboardController::class)
        ->middleware('role:user')
        ->name('user.dashboard');

    // User-facing conversion history (own records only; scoped server-side to
    // the authenticated user id, never a request parameter).
    Route::get('/user/conversion-history', [UserConversionHistoryController::class, 'index'])
        ->middleware('role:user')
        ->name('user.conversion-history');

    // User My Profile (always the authenticated user; no id from the request).
    Route::middleware('role:user')->group(function () {
        Route::get('/user/profile', [UserProfileController::class, 'edit'])->name('user.profile.edit');
        Route::patch('/user/profile', [UserProfileController::class, 'update'])->name('user.profile.update');
        Route::put('/user/profile/password', [UserProfileController::class, 'updatePassword'])->name('user.profile.password');
    });

    // Lightweight QR generation tracking. No payload is accepted; attribution
    // is the authenticated user. Throttled to curb abuse.
    Route::post('/qr/track', [QrTrackingController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('qr.track');

    // Compatibility landing: /home and /dashboard dispatch each authenticated
    // user to their role's dashboard. This preserves route('home')/route('dashboard')
    // references and redirect()->intended() defaults from the auth code.
    Route::get('/home', HomeController::class)->name('home');
    Route::get('/dashboard', HomeController::class)->name('dashboard');

    // ── Owner-only: User Management ──────────────────────────────────────
    // Authorization is enforced server-side by the Spatie role middleware.
    // State changes use PATCH/DELETE (never GET) and are CSRF-protected.
    Route::middleware('role:owner')->group(function () {
        Route::get('/owner/users', [UserManagementController::class, 'index'])->name('owner.users.index');
        // Static segments must precede the /{user} wildcard so they are not
        // captured as a user id.
        Route::get('/owner/users/create', [UserManagementController::class, 'create'])->name('owner.users.create');
        Route::post('/owner/users', [UserManagementController::class, 'store'])->name('owner.users.store');
        Route::get('/owner/users/{user}/edit', [UserManagementController::class, 'edit'])->name('owner.users.edit');
        Route::put('/owner/users/{user}', [UserManagementController::class, 'update'])->name('owner.users.update');
        Route::get('/owner/users/{user}', [UserManagementController::class, 'show'])->name('owner.users.show');
        Route::patch('/owner/users/{user}/status', [UserManagementController::class, 'status'])->name('owner.users.status');
        Route::delete('/owner/users/{user}', [UserManagementController::class, 'destroy'])->name('owner.users.destroy');

        // ── Owner-only: platform-wide Conversion History (metadata only) ──
        Route::get('/owner/conversion-history', [ConversionHistoryController::class, 'index'])
            ->name('owner.conversion-history');

        // Owner-only: Analytics (aggregates over Conversion History)
        Route::get('/owner/analytics', [AnalyticsController::class, 'index'])
            ->name('owner.analytics');

        // ── Owner-only: My Profile ───────────────────────────────────────
        // The account is always the authenticated owner ($request->user());
        // no id is read from the request. State changes use PATCH/PUT + CSRF.
        Route::get('/owner/profile', [ProfileController::class, 'edit'])->name('owner.profile.edit');
        Route::patch('/owner/profile', [ProfileController::class, 'update'])->name('owner.profile.update');
        Route::put('/owner/profile/password', [ProfileController::class, 'updatePassword'])->name('owner.profile.password');

        // ── Owner-only: Application Settings (POST for multipart branding) ──
        Route::get('/owner/application-settings', [ApplicationSettingController::class, 'edit'])->name('owner.settings.edit');
        Route::patch('/owner/application-settings/general', [ApplicationSettingController::class, 'updateGeneral'])->name('owner.settings.general');
        Route::post('/owner/application-settings/branding', [ApplicationSettingController::class, 'updateBranding'])->name('owner.settings.branding');
        Route::patch('/owner/application-settings/conversion', [ApplicationSettingController::class, 'updateConversion'])->name('owner.settings.conversion');
    });
});

// ── Word → PDF ────────────────────────────────────────────────────────────────
Route::post('/convert', [DocumentConversionController::class, 'convert'])->name('document.convert');
Route::get('/convert/status', [DocumentConversionController::class, 'status'])->name('document.status');

// ── PDF → Word ────────────────────────────────────────────────────────────────
Route::post('/pdf-to-word', [PdfToWordController::class, 'convert'])->name('pdf.to.word.convert');
Route::get('/pdf-to-word/status', [PdfToWordController::class, 'status'])->name('pdf.to.word.status');

// ── Image → PDF ───────────────────────────────────────────────────────────────
Route::post('/image-to-pdf', [ImageToPdfController::class, 'convert'])->name('image.to.pdf.convert');

