<?php
 
namespace App\Http\Controllers\Admin;
 
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Event;
use App\Models\Registration;
use App\Models\Certificate;
use Illuminate\Support\Facades\File;
 
class CertificateController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | DISPLAY CERTIFICATES GENERATOR PANEL
    |--------------------------------------------------------------------------
    */
 
    public function index(Event $event, Request $request)
    {
        return redirect()->route('admin.events.show', ['event' => $event->id, 'tab' => 'certificates']);
    }
 
    /*
    |--------------------------------------------------------------------------
    | AUTOMATED BULK GENERATOR WITH TEMPLATE UPLOADER
    |--------------------------------------------------------------------------
    */
 
    public function generate(Request $request)
    {
        $request->validate([
            'event_id' => 'required|exists:events,id',
            'template' => 'nullable|image|mimes:jpeg,png,jpg|max:4096',
        ]);
 
        $eventId = $request->event_id;
        $event = Event::findOrFail($eventId);
 
        // Handle Template Background upload if present
        if ($request->hasFile('template')) {
            $file = $request->file('template');
            
            // Create directory if it doesn't exist
            $templateDirectory = public_path('storage/certificates/templates');
            if (!File::exists($templateDirectory)) {
                File::makeDirectory($templateDirectory, 0755, true);
            }
 
            // Clean up any old template extensions first
            $files = File::files($templateDirectory);
            foreach ($files as $f) {
                if (str_starts_with($f->getFilename(), 'template_' . $eventId . '.')) {
                    File::delete($f->getRealPath());
                }
            }
 
            // Save new template file
            $extension = $file->getClientOriginalExtension();
            $filename = 'template_' . $eventId . '.' . $extension;
            $file->move($templateDirectory, $filename);
 
            // Update event template filename mapping in database
            $event->certificate_template = $filename;
            $event->save();
        }
 
        // Get all checked-in participants without certificates (Eager Loading to prevent N+1 query)
        $issuedRegistrationIds = Certificate::pluck('registration_id');
        $candidates = Registration::with(['user', 'event'])
            ->where('event_id', $eventId)
            ->where('is_checked_in', 1)
            ->whereNotIn('id', $issuedRegistrationIds)
            ->get();
 
        if ($candidates->isEmpty()) {
            return redirect()
                ->back()
                ->with('success', '💡 Semua peserta yang hadir sudah memiliki sertifikat!');
        }
 
        $totalIssued = 0;
        foreach ($candidates as $candidate) {
            $certificate = Certificate::create([
                'registration_id' => $candidate->id,
                'certificate_code' => 'JV-' . strtoupper($eventId . substr(uniqid(), -6)),
                'is_valid' => true,
            ]);
 
            // Generate real certificate PNG image using eager loaded relation
            $this->generateCertificateImage($certificate, $candidate);
 
            $totalIssued++;
        }
 
        return redirect()
            ->back()
            ->with('success', "🎉 Berhasil menerbitkan {$totalIssued} sertifikat secara massal! 🚀");
    }
 
    /**
     * Generate a real certificate image (PNG) based on template and write text.
     *
     * @param Certificate $certificate
     * @param Registration $registration
     * @return void
     */
    private function generateCertificateImage(Certificate $certificate, Registration $registration)
    {
        $event = $registration->event;
        if (!$event) {
            return;
        }

        $user = $registration->user;
        $userName = $user ? $user->name : 'Participant';
        $certificateCode = $certificate->certificate_code;
 
        // Determine template path
        $templateName = $event->certificate_template;
        $templatePath = null;
 
        if (!empty($templateName)) {
            $templatePath = public_path('storage/certificates/templates/' . $templateName);
        }
 
        // Fallback search template_{eventId}.* if not recorded in database
        if (empty($templatePath) || !File::exists($templatePath)) {
            $templateDirectory = public_path('storage/certificates/templates');
            if (File::exists($templateDirectory)) {
                $files = File::files($templateDirectory);
                foreach ($files as $file) {
                    if (str_starts_with($file->getFilename(), 'template_' . $event->id . '.')) {
                        $templatePath = $file->getRealPath();
                        break;
                    }
                }
            }
        }
 
        // Jika template tidak ditemukan, proses tidak boleh crash
        if (empty($templatePath) || !File::exists($templatePath)) {
            return;
        }
 
        // Load template image based on extension (JPG & PNG supported)
        $extension = strtolower(pathinfo($templatePath, PATHINFO_EXTENSION));

        if ($extension === 'png') {
            $image = @imagecreatefrompng($templatePath);
        } elseif (in_array($extension, ['jpg', 'jpeg'])) {
            $image = @imagecreatefromjpeg($templatePath);
        } else {
            return;
        }
 
        if (!$image) {
            return;
        }
 
        // Determine image dimensions
        $width = imagesx($image);
        $height = imagesy($image);
 
        // Find available font path
        $fontPath = resource_path(
            'fonts/Roboto-VariableFont_wdth,wght.ttf'
        );
 
        // Jika font tidak tersedia di sistem, hindari crash
        if (!File::exists($fontPath)) {
            imagedestroy($image);
            return;
        }
 
        // Allocate premium text color (Charcoal: RGB 33, 37, 41)
        $textColor = imagecolorallocate($image, 33, 37, 41);
        if ($textColor === false) {
            $textColor = imagecolorallocate($image, 0, 0, 0);
        }
 
        // Calculate proportional font size depending on image dimensions
        $nameFontSize = max(18, intval($height * 0.045));
        $codeFontSize = max(10, intval($height * 0.02));
 
        // 1. Write Recipient Name (Horizontal Center)
        $nameBBox = imagettfbbox($nameFontSize, 0, $fontPath, $userName);

        if ($nameBBox !== false) {
            $nameWidth = abs($nameBBox[2] - $nameBBox[0]);
            $nameX = intval(($width - $nameWidth) / 2);
            $nameY = intval($height * 0.52); // ~52% height from top
            @imagettftext($image, $nameFontSize, 0, $nameX, $nameY, $textColor, $fontPath, $userName);
        }
 
        // 2. Write Certificate Code (Horizontal Center near bottom)
        $codeBBox = imagettfbbox($codeFontSize, 0, $fontPath, $certificateCode);

        if ($codeBBox !== false) {
            $codeWidth = abs($codeBBox[2] - $codeBBox[0]);
            $codeX = intval(($width - $codeWidth) / 2);
            $codeY = intval($height * 0.85); // ~85% height from top
            @imagettftext($image, $codeFontSize, 0, $codeX, $codeY, $textColor, $fontPath, $certificateCode);
        }
 
        // Create generated directory if not exists
        $generatedDirectory = public_path('storage/certificates/generated');

        if (!File::exists($generatedDirectory)) {
            File::makeDirectory($generatedDirectory, 0755, true);
        }
 
        // Save certificate file as PNG using certificate_code
        $outputFilename = $certificateCode . '.png';
        $outputPath = $generatedDirectory . '/' . $outputFilename;
 
        $saved = @imagepng($image, $outputPath);
        imagedestroy($image);
 
        if (!$saved) {
            return;
        }
 
        if ($saved) {
            // Update certificate_file path in DB - relative path WITHOUT storage/ prefix
            $certificate->certificate_file = 'certificates/generated/' . $outputFilename;
            $certificate->save();
        }
    }
 
    /*
    |--------------------------------------------------------------------------
    | TOGGLE CERTIFICATE VALIDATION STATUS
    |--------------------------------------------------------------------------
    */
 
    public function toggleValid($id)
    {
        $certificate = Certificate::findOrFail($id);
        $certificate->is_valid = !$certificate->is_valid;
        $certificate->save();
 
        $statusMessage = $certificate->is_valid 
            ? "Sertifikat {$certificate->certificate_code} berhasil di-aktifkan! 🟢"
            : "Sertifikat {$certificate->certificate_code} berhasil di-nonaktifkan! 🔴";
 
        return redirect()
            ->back()
            ->with('success', $statusMessage);
    }
}
