<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ClimberMember;
use App\Models\SimaksiRegistration;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ManagementGroupPhotoTest extends TestCase
{
    use RefreshDatabase;

    protected User $superadmin;

    protected User $kasir;

    protected User $gatekeeper;

    protected User $ranger;

    protected function setUp(): void
    {
        parent::setUp();

        $make = fn (string $role) => User::create([
            'name' => ucfirst($role).' Photo Tester',
            'email' => "{$role}-photo@samsara.id",
            'password' => bcrypt('password'),
            'role' => $role,
            'status' => 'active',
        ]);

        $this->superadmin = $make('superadmin');
        $this->kasir = $make('kasir');
        $this->gatekeeper = $make('gatekeeper');
        $this->ranger = $make('ranger');
    }

    protected function makeRegistration(array $overrides = []): SimaksiRegistration
    {
        $reg = SimaksiRegistration::create(array_merge([
            'registration_code' => 'SMK-'.date('Ym').'-'.random_int(100, 999),
            'leader_name' => 'Budi Pendaki',
            'leader_nik' => '3205011234560099',
            'leader_phone' => '081234567899',
            'hiking_date' => Carbon::today()->toDateString(),
            'return_date' => Carbon::tomorrow()->toDateString(),
            'hiking_category' => 'camp',
            'total_climbers' => 2,
            'status' => 'paid',
            'simaksi_fee' => 50000,
            'total_amount' => 50000,
            'payment_status' => 'paid',
            'emergency_contact_name' => 'Keluarga',
            'emergency_contact_phone' => '081200000099',
        ], $overrides));

        ClimberMember::create([
            'simaksi_registration_id' => $reg->id,
            'full_name' => 'Budi Pendaki',
            'nik' => '3205011234560099',
            'gender' => 'L',
            'is_leader' => true,
        ]);

        return $reg;
    }

    public function test_authorized_staff_can_upload_and_replace_group_photo_and_sync_gate_path(): void
    {
        Storage::fake('public');
        $reg = $this->makeRegistration();

        // 1. Kasir mengunggah foto regu pertama kali
        $this->actingAs($this->kasir)
            ->from(route('management.simaksi.show', $reg->id))
            ->post(route('management.simaksi.group_photo', $reg->id), [
                'group_photo' => UploadedFile::fake()->image('regu-awal.jpg', 800, 600),
                'reason' => 'Dokumentasi basecamp',
            ])
            ->assertRedirect(route('management.simaksi.show', $reg->id))
            ->assertSessionHas('success');

        $reg->refresh();
        $firstPath = $reg->group_photo_path;
        $this->assertNotNull($firstPath);
        Storage::disk('public')->assertExists($firstPath);
        $this->assertTrue(AuditLog::where('entity_id', $reg->id)->where('action', 'GROUP_PHOTO_UPLOADED_BY_STAFF')->exists());

        // Simulasikan gate_photo_path menunjuk ke file lama yang sama
        $reg->update(['gate_photo_path' => $firstPath]);

        // 2. Gatekeeper mengganti foto regu dari file
        $this->actingAs($this->gatekeeper)
            ->from(route('management.gate.descent', $reg->id))
            ->post(route('management.simaksi.group_photo', $reg->id), [
                'group_photo' => UploadedFile::fake()->image('regu-baru.png', 900, 600),
                'reason' => 'Foto sebelumnya blur',
            ])
            ->assertRedirect(route('management.gate.descent', $reg->id))
            ->assertSessionHas('success');

        $reg->refresh();
        $secondPath = $reg->group_photo_path;
        $this->assertNotSame($firstPath, $secondPath);
        $this->assertSame($secondPath, $reg->gate_photo_path, 'gate_photo_path harus ikut tersinkronisasi agar photoUrl() tidak 404.');
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);

        $audit = AuditLog::where('entity_id', $reg->id)->where('action', 'GROUP_PHOTO_REPLACED')->latest()->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->gatekeeper->id, $audit->user_id);
        $this->assertSame('Foto sebelumnya blur', $audit->reason);

        // 3. Superadmin mengganti foto via JSON
        $this->actingAs($this->superadmin)
            ->postJson(route('management.simaksi.group_photo', $reg->id), [
                'group_photo' => UploadedFile::fake()->image('regu-final.jpg', 1000, 750),
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $reg->refresh();
        $this->assertNotSame($secondPath, $reg->group_photo_path);
        $this->assertSame($reg->group_photo_path, $reg->gate_photo_path);
        Storage::disk('public')->assertMissing($secondPath);
        Storage::disk('public')->assertExists($reg->group_photo_path);
    }

    public function test_public_group_photo_reupload_keeps_gate_photo_path_in_sync(): void
    {
        Storage::fake('public');
        $reg = $this->makeRegistration();

        // Gatekeeper upload foto saat naik
        $this->actingAs($this->gatekeeper)
            ->post(route('management.gate.ascent.submit', $reg->id), [
                'present_members' => $reg->members()->pluck('id')->all(),
                'team_photo' => UploadedFile::fake()->image('gate.jpg', 800, 600),
            ])
            ->assertRedirect(route('management.gate.index'));

        $reg->refresh();
        $gateOldPath = $reg->gate_photo_path;
        $this->assertNotNull($gateOldPath);
        Storage::disk('public')->assertExists($gateOldPath);

        // Pendaki/pengelola mengganti lewat endpoint E-Tiket publik
        $this->postJson(route('portal.simaksi.upload_group_photo'), [
            'registration_code' => $reg->registration_code,
            'access_token' => $reg->access_token,
            'group_photo' => UploadedFile::fake()->image('tiket-baru.jpg', 800, 600),
        ])->assertOk()->assertJsonPath('success', true);

        $reg->refresh();
        $this->assertNotSame($gateOldPath, $reg->group_photo_path);
        $this->assertSame($reg->group_photo_path, $reg->gate_photo_path);
        Storage::disk('public')->assertMissing($gateOldPath);
        Storage::disk('public')->assertExists($reg->gate_photo_path);
    }

    public function test_ranger_cannot_replace_group_photo(): void
    {
        Storage::fake('public');
        $reg = $this->makeRegistration();

        $this->actingAs($this->ranger)
            ->postJson(route('management.simaksi.group_photo', $reg->id), [
                'group_photo' => UploadedFile::fake()->image('hack.jpg', 400, 300),
            ])
            ->assertForbidden();

        $this->assertNull($reg->fresh()->group_photo_path);
    }

    public function test_replace_group_photo_validates_image_file(): void
    {
        Storage::fake('public');
        $reg = $this->makeRegistration();

        $this->actingAs($this->kasir)
            ->post(route('management.simaksi.group_photo', $reg->id), [])
            ->assertSessionHasErrors('group_photo');

        $this->actingAs($this->kasir)
            ->post(route('management.simaksi.group_photo', $reg->id), [
                'group_photo' => UploadedFile::fake()->create('dokumen.pdf', 100, 'application/pdf'),
            ])
            ->assertSessionHasErrors('group_photo');
    }

    public function test_management_views_render_photo_controls_and_gatekeeper_file_picker(): void
    {
        $paid = $this->makeRegistration(['status' => 'paid']);
        $checkedIn = $this->makeRegistration(['status' => 'checked_in', 'checked_in_at' => now()]);

        // SIMAKSI detail (kasir/superadmin)
        $this->actingAs($this->kasir)
            ->get(route('management.simaksi.show', $paid->id))
            ->assertOk()
            ->assertSee('Foto Regu Rombongan')
            ->assertSee('replaceGroupPhotoModal', false)
            ->assertSee('Pilih dari File');

        // Meja kasir (desk)
        $this->actingAs($this->kasir)
            ->get(route('management.desk.show', $checkedIn->id))
            ->assertOk()
            ->assertSee('replaceGroupPhotoModal', false)
            ->assertSee('Pilih dari File');

        // Gatekeeper ascent: wajib ada opsi file tanpa capture="environment"
        $ascentResponse = $this->actingAs($this->gatekeeper)
            ->get(route('management.gate.ascent', $paid->id))
            ->assertOk()
            ->assertSee('Ambil foto')
            ->assertSee('Pilih dari file')
            ->assertSee('id="teamPhotoFileInput"', false)
            ->assertSee('id="teamPhotoCameraInput"', false);

        $html = $ascentResponse->getContent();
        $this->assertMatchesRegularExpression('/id="teamPhotoFileInput"[^>]*accept="image\/jpeg,image\/png,image\/webp"/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="teamPhotoFileInput"[^>]*capture=/', $html);

        // Gatekeeper descent: modal ganti foto tersedia
        $this->actingAs($this->gatekeeper)
            ->get(route('management.gate.descent', $checkedIn->id))
            ->assertOk()
            ->assertSee('replaceGroupPhotoModal', false)
            ->assertSee('Pilih dari File');
    }
}
