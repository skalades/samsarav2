@props([
  'registration',
  'id' => 'replaceGroupPhotoModal',
])
@php
  $currentPhoto = $registration->photoUrl();
  $hasPhoto = (bool) $currentPhoto;
@endphp

<x-ui.modal
  :id="$id"
  :title="($hasPhoto ? 'Ganti Foto Regu · ' : 'Unggah Foto Regu · ').$registration->registration_code"
  eyebrow="Identifikasi SAR & Dokumentasi"
  maxWidth="sm:max-w-md"
>
  <form
    method="POST"
    action="{{ route('management.simaksi.group_photo', $registration->id) }}"
    enctype="multipart/form-data"
    class="space-y-4"
    onsubmit="return validateGroupPhotoModal(this)"
  >
    @csrf

    {{-- Pratinjau foto baru / foto saat ini --}}
    <div class="relative rounded-xl overflow-hidden bg-canvas ring-1 ring-line aspect-video flex items-center justify-center">
      <img
        data-photo-preview
        src="{{ $currentPhoto ?? '' }}"
        alt="Foto regu {{ $registration->registration_code }}"
        class="{{ $hasPhoto ? '' : 'hidden' }} w-full h-full object-cover"
      >
      <div data-photo-placeholder class="{{ $hasPhoto ? 'hidden' : 'flex' }} flex-col items-center gap-1.5 text-center px-4 text-muted">
        <x-ui.icon name="camera" class="w-8 h-8 text-subtle" />
        <span class="text-xs font-medium">Belum ada foto regu terpilih</span>
      </div>
      <span data-photo-new-badge class="hidden absolute top-2 right-2 px-2 py-0.5 rounded-md bg-emerald-600/90 text-white text-[10px] font-semibold">Foto baru siap diunggah</span>
    </div>

    {{-- Sumber foto: file/galeri atau kamera --}}
    <div class="space-y-2">
      <p class="text-[11px] font-semibold uppercase tracking-wider text-muted">Pilih Sumber Foto</p>
      <div class="grid grid-cols-2 gap-2">
        <label class="flex items-center justify-center gap-2 h-11 px-3 rounded-xl bg-raised hover:bg-hover ring-1 ring-line-strong text-xs font-semibold text-ink cursor-pointer transition active:scale-95">
          <x-ui.icon name="file" class="w-4 h-4 text-brand shrink-0" />
          <span>Pilih dari File</span>
          <input
            type="file"
            name="group_photo"
            data-source-input="file"
            accept="image/jpeg,image/png,image/webp"
            class="sr-only"
            onchange="handleModalGroupPhotoPick(this)"
          >
        </label>

        <label class="flex items-center justify-center gap-2 h-11 px-3 rounded-xl bg-raised hover:bg-hover ring-1 ring-line-strong text-xs font-semibold text-ink cursor-pointer transition active:scale-95">
          <x-ui.icon name="camera" class="w-4 h-4 text-emerald-400 shrink-0" />
          <span>Ambil Kamera</span>
          <input
            type="file"
            data-source-input="camera"
            accept="image/*"
            capture="environment"
            class="sr-only"
            onchange="handleModalGroupPhotoPick(this)"
          >
        </label>
      </div>
      <p class="text-[11px] text-subtle">Format JPG, PNG, atau WebP (maks 15 MB). Otomatis dikompres &amp; dibubuhi watermark resmi.</p>
      <p data-photo-error class="hidden text-xs font-medium text-rose-300"></p>
    </div>

    <div>
      <label for="{{ $id }}Reason" class="label">Alasan Penggantian (Opsional)</label>
      <input
        id="{{ $id }}Reason"
        type="text"
        name="reason"
        maxlength="500"
        placeholder="mis. Foto sebelumnya blur / anggota belum lengkap"
        class="field"
      >
    </div>

    <div class="flex items-center justify-end gap-2 pt-2 border-t border-line">
      <x-ui.button variant="secondary" onclick="document.getElementById('{{ $id }}').classList.add('hidden')">Batal</x-ui.button>
      <x-ui.button type="submit" variant="primary" icon="check">
        {{ $hasPhoto ? 'Simpan Foto Baru' : 'Unggah Foto' }}
      </x-ui.button>
    </div>
  </form>
</x-ui.modal>

@once
  @push('scripts')
    <script>
      function handleModalGroupPhotoPick(input) {
        const form = input.closest('form');
        if (!form || !input.files || !input.files[0]) return;

        // Pastikan hanya input yang aktif yang membawa name="group_photo"
        form.querySelectorAll('[data-source-input]').forEach((el) => {
          if (el === input) {
            el.setAttribute('name', 'group_photo');
          } else {
            el.removeAttribute('name');
            el.value = '';
          }
        });

        const file = input.files[0];
        const preview = form.querySelector('[data-photo-preview]');
        const placeholder = form.querySelector('[data-photo-placeholder]');
        const badge = form.querySelector('[data-photo-new-badge]');
        const err = form.querySelector('[data-photo-error]');

        if (preview) {
          if (preview.dataset.objectUrl) URL.revokeObjectURL(preview.dataset.objectUrl);
          const url = URL.createObjectURL(file);
          preview.dataset.objectUrl = url;
          preview.src = url;
          preview.classList.remove('hidden');
        }
        placeholder?.classList.add('hidden');
        badge?.classList.remove('hidden');
        if (err) {
          err.textContent = '';
          err.classList.add('hidden');
        }
      }

      function validateGroupPhotoModal(form) {
        const active = form.querySelector('input[name="group_photo"]');
        const hasFile = active && active.files && active.files.length > 0;
        if (!hasFile) {
          const err = form.querySelector('[data-photo-error]');
          if (err) {
            err.textContent = 'Pilih berkas foto regu terlebih dahulu (dari file atau kamera).';
            err.classList.remove('hidden');
          }
          return false;
        }
        return true;
      }
    </script>
  @endpush
@endonce
