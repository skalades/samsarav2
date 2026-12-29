<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SimaksiRegistration;
use App\Services\AuditService;
use App\Services\GroupPhotoService;
use App\Services\SimaksiService;
use App\Services\TicketPdfService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class SimaksiController extends Controller
{
    public function __construct(
        protected SimaksiService $simaksiService
    ) {}

    public function index(Request $request)
    {
        $status = $request->query('status');
        $search = $request->query('search');

        $query = SimaksiRegistration::with(['members', 'reviewer']);

        if ($status) {
            if ($status === 'pending') {
                $query->whereIn('status', ['pending', 'submitted', 'needs_revision', 'approved']);
            } elseif ($status === 'paid') {
                $query->where('status', 'paid');
            } else {
                $query->where('status', $status);
            }
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('registration_code', 'like', "%{$search}%")
                    ->orWhere('leader_name', 'like', "%{$search}%")
                    ->orWhere('leader_phone', 'like', "%{$search}%")
                    ->orWhere('unique_code', $search);
            });
        }

        $registrations = $query->latest()->paginate(15)->withQueryString();

        $byStatus = SimaksiRegistration::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $statusCounts = [
            'all' => (int) $byStatus->sum(),
            'pending' => collect(SimaksiRegistration::STATUS_PENDING_GROUP)->sum(fn ($s) => (int) ($byStatus[$s] ?? 0)),
        ];
        foreach (['paid', 'gate_cleared', 'checked_in', 'returned', 'completed', 'rejected'] as $s) {
            $statusCounts[$s] = (int) ($byStatus[$s] ?? 0);
        }

        return view('management.simaksi.index', compact('registrations', 'status', 'search', 'statusCounts'));
    }

    public function show(int $id)
    {
        $registration = SimaksiRegistration::with(['members', 'reviewer', 'checkInOfficer'])->findOrFail($id);

        $auditLogs = AuditLog::where('entity_type', 'SimaksiRegistration')
            ->where('entity_id', $registration->id)
            ->latest()
            ->get();

        return view('management.simaksi.show', compact('registration', 'auditLogs'));
    }

    public function approve(Request $request, int $id)
    {
        $registration = SimaksiRegistration::findOrFail($id);
        $notes = $request->input('notes');

        $this->simaksiService->approve($registration, Auth::id(), $notes);

        return redirect()->route('management.simaksi.show', $id)
            ->with('success', "Permohonan SIMAKSI {$registration->registration_code} berhasil DISETUJUI.");
    }

    public function reject(Request $request, int $id)
    {
        $request->validate([
            'rejection_reason' => 'required|string|min:5',
        ]);

        $registration = SimaksiRegistration::findOrFail($id);
        $reason = $request->input('rejection_reason');

        $this->simaksiService->reject($registration, Auth::id(), $reason);

        return redirect()->route('management.simaksi.show', $id)
            ->with('success', "Permohonan SIMAKSI {$registration->registration_code} telah DITOLAK dengan alasan tersimpan.");
    }

    public function requestRevision(Request $request, int $id)
    {
        $request->validate([
            'revision_notes' => 'required|string|min:5',
        ]);

        $registration = SimaksiRegistration::findOrFail($id);
        $notes = $request->input('revision_notes');

        $this->simaksiService->requestRevision($registration, Auth::id(), $notes);

        return redirect()->route('management.simaksi.show', $id)
            ->with('success', "Instruksi perbaikan dikirim untuk SIMAKSI {$registration->registration_code}.");
    }

    public function markPaid(Request $request, int $id)
    {
        $registration = SimaksiRegistration::findOrFail($id);

        $method = $request->input('payment_method');
        if (empty($method)) {
            $method = $registration->payment_method ?? ($registration->payment_proof_path ? 'transfer' : 'cash_pos');
        }

        $this->simaksiService->markAsPaid($registration, $method, Auth::id());

        if ($request->input('redirect_to') === 'index') {
            return redirect()->route('management.simaksi.index')
                ->with('success', "Pembayaran SIMAKSI {$registration->registration_code} via ".strtoupper($method).' berhasil dikonfirmasi (PAID).');
        }

        return redirect()->route('management.simaksi.show', $id)
            ->with('success', "Pembayaran SIMAKSI {$registration->registration_code} via ".strtoupper($method).' berhasil diverifikasi lunas (PAID). Tiket siap digunakan check-in.');
    }

    /**
     * Protected KTP Document Streamer (UU PDP Compliance)
     * Restricts KTP access strictly to authenticated management staff
     */
    public function ktp(int $id)
    {
        $registration = SimaksiRegistration::findOrFail($id);
        if (! $registration->leader_ktp_path) {
            abort(404, 'Dokumen KTP tidak ditemukan atau telah dimusnahkan secara otomatis demi privasi (UU PDP).');
        }

        $disk = Storage::disk('local')->exists($registration->leader_ktp_path)
            ? 'local'
            : (Storage::disk('public')->exists($registration->leader_ktp_path) ? 'public' : null);

        if (! $disk) {
            abort(404, 'Berkas fisik KTP tidak ditemukan pada penyimpanan server.');
        }

        return Storage::disk($disk)->response($registration->leader_ktp_path);
    }

    /**
     * Unggah atau ganti foto regu rombongan oleh pengelola (Superadmin, Kasir, Gatekeeper).
     * Otomatis dikompres ke WebP, dibubuhi watermark resmi, dan sinkronisasi gate_photo_path.
     */
    public function replaceGroupPhoto(Request $request, int $id, GroupPhotoService $photoService)
    {
        $request->validate([
            'group_photo' => 'required|file|mimes:jpg,jpeg,png,webp|max:15360',
            'reason' => 'nullable|string|max:500',
        ], [
            'group_photo.required' => 'Pilih berkas foto regu terlebih dahulu.',
            'group_photo.mimes' => 'Format foto harus JPG, JPEG, PNG, atau WebP.',
            'group_photo.max' => 'Ukuran foto maksimal 15 MB.',
        ]);

        $registration = SimaksiRegistration::findOrFail($id);
        $previousPath = $registration->photoUrl() ? ($registration->gate_photo_path ?: $registration->group_photo_path) : null;
        $hadPhoto = (bool) $previousPath;

        try {
            $path = $photoService->processAndStore(
                $registration,
                $request->file('group_photo'),
                syncGatePhoto: (bool) $registration->gate_photo_path
            );

            AuditService::log(
                action: $hadPhoto ? 'GROUP_PHOTO_REPLACED' : 'GROUP_PHOTO_UPLOADED_BY_STAFF',
                entityType: 'SimaksiRegistration',
                entityId: $registration->id,
                description: ($hadPhoto ? 'Foto regu diganti' : 'Foto regu diunggah')." oleh petugas untuk {$registration->registration_code} ({$registration->leader_name}).",
                reason: $request->input('reason'),
                payload: [
                    'code' => $registration->registration_code,
                    'path' => $path,
                    'previous_path' => $previousPath,
                ]
            );
        } catch (\Throwable $e) {
            report($e);

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal memproses foto regu. Pastikan berkas berupa foto JPG, PNG, atau WebP yang valid.',
                ], 500);
            }

            return back()->with('error', 'Gagal memproses foto regu. Pastikan berkas berupa foto JPG, PNG, atau WebP yang valid.');
        }

        $message = $hadPhoto
            ? "Foto regu {$registration->registration_code} berhasil diganti & dibubuhi watermark resmi."
            : "Foto regu {$registration->registration_code} berhasil diunggah & dibubuhi watermark resmi.";

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'photo_url' => asset('storage/'.$path),
                'uploaded_at' => $registration->fresh()->group_photo_uploaded_at?->translatedFormat('d M Y, H:i').' WIB',
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Download Official SIMAKSI PDF for Management Staff
     */
    public function downloadTicketPdf(int $id, TicketPdfService $pdfService)
    {
        $registration = SimaksiRegistration::with(['members', 'reviewer', 'checkInOfficer'])->findOrFail($id);
        $pdf = $pdfService->generate($registration);

        return $pdf->download('E-Tiket_SIMAKSI_'.$registration->registration_code.'.pdf');
    }

    /**
     * Hapus permanen SIMAKSI beserta seluruh data terkait (khusus Superadmin).
     */
    public function destroy(Request $request, int $id)
    {
        $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $registration = SimaksiRegistration::findOrFail($id);
        $summary = $this->simaksiService->deleteWithRelated(
            registration: $registration,
            officerId: Auth::id(),
            reason: $request->input('reason'),
        );

        return redirect()->route('management.simaksi.index')
            ->with('success', "SIMAKSI {$summary['registration_code']} dan data terkait (Ojek: {$summary['ojek_trips']}, Sewa: {$summary['rental_records']}, POS: {$summary['pos_orders']}, WA: {$summary['whatsapp_messages']}) berhasil dihapus permanen.");
    }
}
