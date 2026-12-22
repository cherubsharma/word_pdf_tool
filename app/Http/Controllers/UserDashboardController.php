<?php

namespace App\Http\Controllers;

use App\Models\ConversionHistory;
use App\Services\UserDashboardService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * User Dashboard — personal overview.
 *
 * Authorization is enforced at the route level (auth + active + role:user).
 * The user id comes only from the authenticated session; no request input
 * (query string, route or body) is read.
 */
class UserDashboardController extends Controller
{
    public function __construct(private readonly UserDashboardService $dashboard)
    {
    }

    public function __invoke(Request $request): View
    {
        $user = $request->user();

        return view('dashboard.user', [
            'user'   => $user,
            'stats'  => $this->dashboard->overview($user->id),
            'recent' => $this->dashboard->recent($user->id),
            'trend'  => $this->dashboard->trend($user->id),
            'tools'  => [
                ['key' => 'word_to_pdf',   'tab' => 'word-to-pdf',   'label' => ConversionHistory::toolLabelFor('word_to_pdf'),   'desc' => 'Turn .docx files into PDF'],
                ['key' => 'pdf_to_word',   'tab' => 'pdf-to-word',   'label' => ConversionHistory::toolLabelFor('pdf_to_word'),   'desc' => 'Turn PDF files into Word'],
                ['key' => 'image_to_pdf',  'tab' => 'image-to-pdf',  'label' => ConversionHistory::toolLabelFor('image_to_pdf'),  'desc' => 'Combine images into one PDF'],
                ['key' => 'qr_generator',  'tab' => 'qr-generator',  'label' => ConversionHistory::toolLabelFor('qr_generator'),  'desc' => 'Create a QR code'],
            ],
        ]);
    }
}
