<x-app-layout>
    <div class="py-4 sm:py-8">
        <div class="mx-auto max-w-4xl px-3 sm:px-6 lg:px-8">
            <div class="bg-white/90 dark:bg-gray-800/90 backdrop-blur-md rounded-xl border border-gray-200/50 dark:border-gray-700/50 shadow-sm">
                <div class="px-4 sm:px-6 py-4 border-b border-gray-200/50 dark:border-gray-700/50">
                    <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">
                        {{ __('messages.edit_asset') ?? __('messages.edit_asset') }}
                    </h2>
                </div>
                <div class="p-4 sm:p-6">
                    <form method="POST" action="{{ route('assets.update', $asset) }}" enctype="multipart/form-data" class="space-y-6">
                        @csrf
                        @method('PUT')

                        <!-- Image Upload (Edit - Dual-Trigger Camera & Gallery) -->
                        @php
                            $firstAttachment = $asset->attachments;
                            $previewPath = $firstAttachment
                                ? asset('storage/'.$firstAttachment->path)
                                : null;
                        @endphp

                        <div x-data="{
                                previewUrl: @js($previewPath),
                                fileName: null,
                                compressing: false,
                                setPreview(file) {
                                    if (this.previewUrl && this.previewUrl.startsWith('blob:')) {
                                        URL.revokeObjectURL(this.previewUrl);
                                    }
                                    this.previewUrl = URL.createObjectURL(file);
                                },
                                syncMainInput(file) {
                                    const dataTransfer = new DataTransfer();
                                    dataTransfer.items.add(file);
                                    this.$refs.mainInput.files = dataTransfer.files;
                                },
                                async compressImage(file) {
                                    return new Promise((resolve, reject) => {
                                        const reader = new FileReader();
                                        reader.onerror = () => reject(new Error('Failed to read image file'));
                                        reader.onload = (event) => {
                                            const img = new Image();
                                            img.onerror = () => reject(new Error('Failed to decode image'));
                                            img.onload = () => {
                                                const canvas = document.createElement('canvas');
                                                let width = img.width;
                                                let height = img.height;
                                                const maxDim = 1920;

                                                if (width > maxDim || height > maxDim) {
                                                    if (width > height) {
                                                        height = Math.round(height * (maxDim / width));
                                                        width = maxDim;
                                                    } else {
                                                        width = Math.round(width * (maxDim / height));
                                                        height = maxDim;
                                                    }
                                                }

                                                canvas.width = width;
                                                canvas.height = height;
                                                const ctx = canvas.getContext('2d');
                                                if (!ctx) {
                                                    return reject(new Error('Canvas context unavailable'));
                                                }
                                                ctx.drawImage(img, 0, 0, width, height);

                                                canvas.toBlob((blob) => {
                                                    if (!blob) {
                                                        return reject(new Error('Canvas compression failed'));
                                                    }
                                                    const jpgName = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                                                    const newFile = new File([blob], jpgName, {
                                                        type: 'image/jpeg',
                                                        lastModified: Date.now()
                                                    });
                                                    resolve(newFile);
                                                }, 'image/jpeg', 0.8);
                                            };
                                            img.src = event.target.result;
                                        };
                                        reader.readAsDataURL(file);
                                    });
                                },
                                async handleFileSelect(event) {
                                    const trigger = event.target;
                                    if (!trigger.files || !trigger.files.length) {
                                        return;
                                    }

                                    const originalFile = trigger.files[0];
                                    if (!originalFile.type.startsWith('image/')) {
                                        this.syncMainInput(originalFile);
                                        this.fileName = originalFile.name;
                                        this.setPreview(originalFile);
                                        trigger.value = '';
                                        return;
                                    }

                                    this.compressing = true;
                                    try {
                                        const compressedFile = await this.compressImage(originalFile);
                                        this.syncMainInput(compressedFile);
                                        this.fileName = compressedFile.name;
                                        this.setPreview(compressedFile);
                                    } catch (error) {
                                        console.error('Image compression error:', error);
                                        this.syncMainInput(originalFile);
                                        this.fileName = originalFile.name;
                                        this.setPreview(originalFile);
                                    } finally {
                                        this.compressing = false;
                                        trigger.value = '';
                                    }
                                }
                            }" class="space-y-3">
                            <x-input-label for="attachment" :value="__('messages.asset_image')" />

                            <!-- Hidden main file input submitted with the form & read by AI Scan -->
                            <input
                                id="attachment"
                                name="attachment"
                                type="file"
                                accept="image/*"
                                x-ref="mainInput"
                                class="sr-only"
                            />
                            <!-- Separate mobile triggers: Camera vs Gallery -->
                            <input
                                type="file"
                                accept="image/*"
                                capture="environment"
                                x-ref="cameraInput"
                                @change="handleFileSelect($event)"
                                class="sr-only"
                            />
                            <input
                                type="file"
                                accept="image/*"
                                x-ref="galleryInput"
                                @change="handleFileSelect($event)"
                                class="sr-only"
                            />

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <button
                                    type="button"
                                    @click="$refs.cameraInput.click()"
                                    class="inline-flex items-center justify-center gap-2 px-4 py-2.5 min-h-[44px] rounded-lg border border-indigo-200 dark:border-indigo-700 bg-indigo-50 dark:bg-indigo-950/40 text-accent hover:bg-indigo-100 dark:hover:bg-indigo-900/50 text-sm font-semibold transition-colors focus:outline-none focus:ring-2 focus:ring-accent"
                                >
                                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 13a3 3 0 11-6 0 3 3 0 016 0z" />
                                    </svg>
                                    <span>Ambil Foto</span>
                                </button>

                                <button
                                    type="button"
                                    @click="$refs.galleryInput.click()"
                                    class="inline-flex items-center justify-center gap-2 px-4 py-2.5 min-h-[44px] rounded-lg border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900/50 text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700/60 text-sm font-semibold transition-colors focus:outline-none focus:ring-2 focus:ring-accent"
                                >
                                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                    <span>Pilih dari Galeri</span>
                                </button>
                            </div>

                            <p x-show="fileName" x-cloak class="text-xs text-gray-500 dark:text-gray-400 truncate" x-text="fileName"></p>

                            <div class="min-h-[1.25rem] mt-1 space-y-1">
                                <div x-show="compressing" class="text-sm text-accent flex items-center gap-2" x-cloak>
                                    <svg class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                    {{ __('messages.optimizing_image') }}
                                </div>

                                <x-input-error :messages="$errors->get('attachment')" />
                            </div>

                            <!-- Preview -->
                            <div class="min-h-[7rem]" x-show="previewUrl" x-cloak>
                                <p class="text-sm text-gray-600 dark:text-gray-300 mb-2">{{ __('messages.current_new_preview') }}</p>
                                <img :src="previewUrl" alt="Preview" class="h-24 w-auto object-cover rounded-md border border-gray-200 dark:border-gray-700 shadow-sm">
                            </div>

                            <!-- AI Scan -->
                            <div class="pt-1" x-data="{ scanning: false, error: null, success: null }">
                                <x-primary-button type="button"
                                    @click="
                                        if(document.getElementById('attachment').files.length === 0) {
                                            error = 'Please select a new image first';
                                            success = null;
                                            return;
                                        }
                                        error = null;
                                        success = null;
                                        scanning = true;
                                        let formData = new FormData();
                                        formData.append('image', document.getElementById('attachment').files[0]);
                                        formData.append('_token', '{{ csrf_token() }}');

                                        fetch('{{ route('assets.ocr-scan') }}', {
                                            method: 'POST',
                                            body: formData
                                        })
                                        .then(async res => {
                                            if (!res.ok) {
                                                const errText = await res.text();
                                                try {
                                                    const errJson = JSON.parse(errText);
                                                    throw new Error(errJson.error || 'Server error: ' + res.status);
                                                } catch (e) {
                                                    throw new Error('Server error: ' + res.status);
                                                }
                                            }
                                            return res.json();
                                        })
                                        .then(data => {
                                            scanning = false;
                                            if(data.error) throw new Error(data.error);

                                            if(data.extracted.asset_name) document.getElementById('name').value = data.extracted.asset_name;
                                            if(data.extracted.serial_number) document.getElementById('serial_number').value = data.extracted.serial_number;
                                            if(data.extracted.brand) document.getElementById('vendor').value = data.extracted.brand;

                                            success = 'Scan completed successfully! Please verify the extracted details.';
                                        })
                                        .catch(err => {
                                            scanning = false;
                                            error = err.message || 'Failed to scan image';
                                        });
                                    "
                                    x-bind:disabled="scanning"
                                >
                                    <span x-show="!scanning">{{ __('messages.ai_scan_details') }}</span>
                                    <span x-show="scanning" x-cloak>{{ __('messages.scanning') }}</span>
                                </x-primary-button>
                                <div class="min-h-[1.25rem] mt-2">
                                    <p x-show="error" class="text-sm text-red-600 dark:text-red-400" x-text="error" x-cloak></p>
                                    <p x-show="success" class="text-sm text-green-600 dark:text-green-400" x-text="success" x-cloak></p>
                                </div>
                                <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 italic">{{ __('messages.disclaimer_ai_scans_may_occasionally_be_inaccurate') }}</p>
                            </div>
                        </div>

                        <!-- Responsive Adaptive Grid Layout -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-4 items-start">

                            <!-- Tag (Alpine Combobox) -->
                            <x-combobox
                                name="tag"
                                id="tag"
                                :label="__('messages.asset_tag')"
                                :value="$asset->tag ?? ''"
                                :options="$existingTags->pluck('tag')->values()"
                                :placeholder="__('messages.select_or_type_a_new_tag')"
                                :required="true"
                            />

                            <!-- Serial Number -->
                            <div>
                                <x-input-label for="serial_number" :value="__('messages.serial_number')" />
                                <x-text-input
                                    id="serial_number"
                                    name="serial_number"
                                    type="text"
                                    class="mt-1 block w-full text-base sm:text-sm"
                                    value="{{ old('serial_number', $asset->serial_number) }}"
                                />
                                <div class="min-h-[1.25rem] mt-1">
                                    <x-input-error :messages="$errors->get('serial_number')" />
                                </div>
                            </div>

                            <!-- Name -->
                            <div>
                                <x-input-label for="name" :value="__('messages.asset_name')" />
                                <x-text-input
                                    id="name"
                                    name="name"
                                    type="text"
                                    class="mt-1 block w-full text-base sm:text-sm"
                                    required
                                    value="{{ old('name', $asset->name) }}"
                                />
                                <div class="min-h-[1.25rem] mt-1">
                                    <x-input-error :messages="$errors->get('name')" />
                                </div>
                            </div>

                            <!-- Model -->
                            <div>
                                <x-input-label for="model" :value="__('messages.model')" />
                                <x-text-input
                                    id="model"
                                    name="model"
                                    type="text"
                                    class="mt-1 block w-full text-base sm:text-sm"
                                    value="{{ old('model', $asset->model) }}"
                                />
                                <div class="min-h-[1.25rem] mt-1">
                                    <x-input-error :messages="$errors->get('model')" />
                                </div>
                            </div>

                            <!-- Category -->
                            <div>
                                <x-input-label for="category_id" :value="__('messages.category')" />
                                <select
                                    id="category_id"
                                    name="category_id"
                                    class="mt-1 block w-full text-base sm:text-sm rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900/50 dark:text-gray-100 shadow-sm focus:ring-accent focus:border-accent"
                                    required
                                >
                                    @foreach ($categories as $category)
                                        @if (old('category_id', $asset->category_id) == $category->id)
                                            <option value="{{ $category->id }}" selected>
                                                {{ $category->name }}{{ Auth::user()->isSuperAdmin() && $category->property ? ' - ' . $category->property->name : '' }}
                                            </option>
                                        @else
                                            <option value="{{ $category->id }}">
                                                {{ $category->name }}{{ Auth::user()->isSuperAdmin() && $category->property ? ' - ' . $category->property->name : '' }}
                                            </option>
                                        @endif
                                    @endforeach
                                </select>
                                <div class="min-h-[1.25rem] mt-1">
                                    <x-input-error :messages="$errors->get('category_id')" />
                                </div>
                            </div>

                            <!-- Purchase Date -->
                            <div>
                                <x-input-label for="purchase_date" :value="__('messages.purchase_date')" />
                                <x-text-input
                                    id="purchase_date"
                                    name="purchase_date"
                                    type="date"
                                    class="mt-1 block w-full text-base sm:text-sm"
                                    :value="old('purchase_date', $asset->purchase_date?->format('Y-m-d'))"
                                />
                                <div class="min-h-[1.25rem] mt-1">
                                    <x-input-error :messages="$errors->get('purchase_date')" />
                                </div>
                            </div>

                            @if (Auth::user()->hasExecutiveOversight())
                                <!-- Executive can choose any department -->
                                <div>
                                    <x-input-label for="department_id" :value="__('messages.department')" />
                                    <select
                                        id="department_id"
                                        name="department_id"
                                        class="mt-1 block w-full text-base sm:text-sm rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900/50 dark:text-gray-100 shadow-sm focus:ring-accent focus:border-accent"
                                    >
                                        <option value="">—</option>
                                        @foreach ($departments as $department)
                                            <option value="{{ $department->id }}"
                                                @selected(old('department_id', $asset->department_id) == $department->id)>
                                                {{ $department->name }}{{ Auth::user()->isSuperAdmin() && $department->property ? ' - ' . $department->property->name : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <div class="min-h-[1.25rem] mt-1">
                                        <x-input-error :messages="$errors->get('department_id')" />
                                    </div>
                                </div>
                            @else
                                <!-- Non-executive: locked to their department -->
                                <div>
                                    <x-input-label for="department_id" :value="__('messages.department')" />
                                    <select
                                        id="department_id"
                                        name="department_id"
                                        disabled
                                        class="mt-1 block w-full text-base sm:text-sm rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900/50 text-gray-500 dark:text-gray-400 shadow-sm focus:ring-accent focus:border-accent"
                                    >
                                        <option value="{{ old('department_id', $asset->department_id) }}" selected>
                                            {{ $asset->department?->name ?? '—' }}
                                        </option>
                                    </select>
                                    <!-- Hidden input ensures value is still submitted -->
                                    <input type="hidden" name="department_id" value="{{ old('department_id', $asset->department_id) }}">
                                    <div class="min-h-[1.25rem] mt-1">
                                        <x-input-error :messages="$errors->get('department_id')" />
                                    </div>
                                </div>
                            @endif

                            {{-- Warranty --}}
                            <div>
                                <x-input-label for="warranty_duration" :value="__('messages.warranty_duration')" />
                                @php
                                    $warranty_duration = 'none';

                                    if ($asset->warranty_date && $asset->purchase_date) {
                                        $purchase = $asset->purchase_date;
                                        $warranty = $asset->warranty_date;

                                        $diffInMonths = $purchase->diffInMonths($warranty);

                                        if ($diffInMonths == 6) {
                                            $warranty_duration = '6m';
                                        } elseif ($diffInMonths == 12) {
                                            $warranty_duration = '1y';
                                        } elseif ($diffInMonths == 24) {
                                            $warranty_duration = '2y';
                                        } elseif ($diffInMonths == 36) {
                                            $warranty_duration = '3y';
                                        }
                                    }

                                    $selectedWarranty = old('warranty_duration', $warranty_duration);
                                @endphp

                                <select name="warranty_duration" id="warranty_duration"
                                        class="mt-1 block w-full text-base sm:text-sm border-gray-300 dark:border-gray-700 dark:bg-gray-900/50 dark:text-gray-100 rounded-md shadow-sm focus:ring-accent focus:border-accent">
                                    <option value="none" {{ $selectedWarranty == 'none' ? 'selected' : '' }}>{{ __('messages.none') }}</option>
                                    <option value="6m" {{ $selectedWarranty == '6m' ? 'selected' : '' }}>{{ __('messages.6_months') }}</option>
                                    <option value="1y" {{ $selectedWarranty == '1y' ? 'selected' : '' }}>{{ __('messages.1_year') }}</option>
                                    <option value="2y" {{ $selectedWarranty == '2y' ? 'selected' : '' }}>{{ __('messages.2_years') }}</option>
                                    <option value="3y" {{ $selectedWarranty == '3y' ? 'selected' : '' }}>{{ __('messages.3_years') }}</option>
                                </select>

                                <div class="min-h-[1.25rem] mt-1">
                                    <x-input-error :messages="$errors->get('warranty_duration')" />
                                </div>
                            </div>

                            <!-- Location (Alpine Combobox) -->
                            <x-combobox
                                name="location"
                                id="location"
                                :label="__('messages.locations')"
                                :value="$asset->location ?? ''"
                                :options="$existingLocations->values()"
                                :placeholder="__('messages.select_or_type_a_new_location')"
                                :required="false"
                            />

                            <!-- Service Type (Alpine Combobox) -->
                            <x-combobox
                                name="service_type"
                                id="service_type"
                                :label="__('messages.service_type')"
                                :value="$asset->service_type ?? ''"
                                :options="$existingServiceTypes->values()"
                                :placeholder="__('messages.select_or_type_a_new_service_type')"
                                :required="false"
                            />

                            <!-- End of Life (EOL) Date -->
                            <div>
                                <x-input-label for="eol_date" :value="__('messages.eol_date')" />
                                <x-text-input
                                    id="eol_date"
                                    name="eol_date"
                                    type="date"
                                    class="mt-1 block w-full text-base sm:text-sm"
                                    :value="old('eol_date', $asset->eol_date?->format('Y-m-d'))"
                                />
                                <div class="min-h-[1.25rem] mt-1">
                                    <x-input-error :messages="$errors->get('eol_date')" />
                                </div>
                            </div>

                            <!-- Purchase Cost -->
                            <div>
                                <x-input-label for="purchase_cost" :value="__('messages.purchase_cost')" />
                                <x-text-input
                                    id="purchase_cost"
                                    name="purchase_cost"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="999999999999999"
                                    inputmode="decimal"
                                    class="mt-1 block w-full text-base sm:text-sm"
                                    value="{{ old('purchase_cost', $asset->purchase_cost) }}"
                                />
                                <div class="min-h-[1.25rem] mt-1">
                                    <x-input-error :messages="$errors->get('purchase_cost')" />
                                </div>
                            </div>

                            <!-- Status -->
                            <div>
                                <x-input-label for="status" :value="__('messages.status')" />
                                <select
                                    id="status"
                                    name="status"
                                    class="mt-1 block w-full text-base sm:text-sm rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900/50 dark:text-gray-100 shadow-sm focus:ring-accent focus:border-accent"
                                >
                                    <option value="in_service" {{ old('status', $asset->status) == 'in_service' ? 'selected' : '' }}>{{ __('messages.in_service') }}</option>
                                    <option value="out_of_service" {{ old('status', $asset->status) == 'out_of_service' ? 'selected' : '' }}>{{ __('messages.out_of_service') }}</option>
                                    <option value="disposed" {{ old('status', $asset->status) == 'disposed' ? 'selected' : '' }}>{{ __('messages.disposed') }}</option>
                                </select>
                                <div class="min-h-[1.25rem] mt-1">
                                    <x-input-error :messages="$errors->get('status')" />
                                </div>
                            </div>

                            <!-- Vendor -->
                            <div>
                                <x-input-label for="vendor" :value="__('messages.vendor')" />
                                <x-text-input
                                    id="vendor"
                                    name="vendor"
                                    type="text"
                                    class="mt-1 block w-full text-base sm:text-sm"
                                    value="{{ old('vendor', $asset->vendor) }}"
                                />
                                <div class="min-h-[1.25rem] mt-1">
                                    <x-input-error :messages="$errors->get('vendor')" />
                                </div>
                            </div>
                        </div>

                        {{-- Remarks --}}
                        <div x-data="{ count: {{ strlen(old('remarks', $asset->remarks ?? '')) }} }">
                            <x-input-label for="remarks" :value="__('messages.remarks')" />

                            <textarea
                                id="remarks"
                                name="remarks"
                                maxlength="120"
                                rows="3"
                                class="mt-1 block w-full text-base sm:text-sm border-gray-300 dark:border-gray-700 dark:bg-gray-900/50 dark:text-gray-100 rounded-md shadow-sm focus:ring-accent focus:border-accent"
                                placeholder="{{ __('messages.add_a_short_note_max_120_chars') }}"
                                x-on:input="count = $event.target.value.length"
                            >{{ old('remarks', $asset->remarks) }}</textarea>

                            <div class="flex justify-between mt-1 text-sm text-gray-500 dark:text-gray-400">
                                <span>{{ __('messages.max_120_characters') }}</span>
                                <span x-text="count + '/120'"></span>
                            </div>

                            <div class="min-h-[1.25rem] mt-1">
                                <x-input-error :messages="$errors->get('remarks')" />
                            </div>
                        </div>

                        {{-- Additional Attachments (Multi-Format, separate from primary photo) --}}
                        <div class="pt-4 border-t border-gray-200/50 dark:border-gray-700/50"
                             x-data="{
                                files: [],
                                onSelect(event) {
                                    this.files = Array.from(event.target.files || []).map(f => ({
                                        name: f.name,
                                        size: f.size < 1024 ? f.size + ' B' : (f.size < 1048576 ? (f.size / 1024).toFixed(1) + ' KB' : (f.size / 1048576).toFixed(2) + ' MB'),
                                        isImage: f.type.startsWith('image/')
                                    }));
                                }
                             }">
                            <x-input-label for="documents" :value="__('messages.additional_attachments')" />
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                {{ __('messages.additional_attachments_hint') }} {{ __('messages.max_files_info') }}
                            </p>

                            <input
                                id="documents"
                                name="documents[]"
                                type="file"
                                multiple
                                accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv"
                                @change="onSelect($event)"
                                class="mt-2 block w-full text-sm text-gray-700 dark:text-gray-200 file:mr-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:uppercase file:tracking-wider file:bg-indigo-50 dark:file:bg-indigo-950/40 file:text-accent hover:file:bg-indigo-100 dark:hover:file:bg-indigo-900/50 file:cursor-pointer border border-gray-300 dark:border-gray-700 rounded-lg bg-white dark:bg-gray-900/50 focus:outline-none focus:ring-2 focus:ring-accent focus:border-accent"
                            />

                            <template x-if="files.length > 0">
                                <ul class="mt-3 space-y-1.5">
                                    <template x-for="(file, idx) in files" :key="idx">
                                        <li class="flex items-center justify-between gap-2 px-3 py-2 rounded-lg bg-gray-50 dark:bg-gray-900/50 border border-gray-200 dark:border-gray-700 text-xs">
                                            <span class="truncate text-gray-800 dark:text-gray-200 font-medium" x-text="file.name"></span>
                                            <div class="flex items-center gap-2 shrink-0">
                                                <template x-if="file.isImage">
                                                    <span class="px-1.5 py-0.5 rounded bg-indigo-100 dark:bg-indigo-900/50 text-accent font-medium">{{ __('messages.auto_compressed_badge') }}</span>
                                                </template>
                                                <span class="text-gray-500 dark:text-gray-400" x-text="file.size"></span>
                                            </div>
                                        </li>
                                    </template>
                                </ul>
                            </template>

                            <div class="min-h-[1.25rem] mt-1">
                                <x-input-error :messages="$errors->get('documents')" />
                                @foreach ($errors->get('documents.*') as $docErrors)
                                    <x-input-error :messages="$docErrors" />
                                @endforeach
                            </div>

                            @if ($asset->documents->isNotEmpty())
                                <ul class="mt-3 space-y-2">
                                    @foreach ($asset->documents as $doc)
                                        <li class="flex flex-wrap items-center justify-between gap-3 px-3 py-2 rounded-lg bg-gray-50 dark:bg-gray-900/50 border border-gray-200 dark:border-gray-700 text-xs">
                                            <div class="flex items-center gap-2.5 min-w-0">
                                                @if ($doc->isImage())
                                                    <img src="{{ route('assets.documents.preview', [$asset, $doc]) }}"
                                                         alt="{{ $doc->original_name }}"
                                                         class="w-9 h-9 rounded object-cover border border-gray-200 dark:border-gray-700 shrink-0">
                                                @else
                                                    <div class="w-9 h-9 rounded bg-gray-200 dark:bg-gray-700 flex items-center justify-center text-[10px] font-bold uppercase text-gray-600 dark:text-gray-300 shrink-0">
                                                        {{ pathinfo($doc->original_name, PATHINFO_EXTENSION) ?: 'FILE' }}
                                                    </div>
                                                @endif
                                                <div class="min-w-0">
                                                    <p class="truncate font-medium text-gray-800 dark:text-gray-200">{{ $doc->original_name }}</p>
                                                    <p class="text-gray-500 dark:text-gray-400">{{ $doc->formattedSize() }}</p>
                                                </div>
                                            </div>
                                            <div class="flex items-center gap-2 shrink-0">
                                                @if ($doc->isImage() || $doc->isPdf())
                                                    <a href="{{ route('assets.documents.preview', [$asset, $doc]) }}" target="_blank"
                                                       class="px-2 py-1 rounded bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700">
                                                        {{ __('messages.preview') }}
                                                    </a>
                                                @endif
                                                <a href="{{ route('assets.documents.download', [$asset, $doc]) }}"
                                                   class="px-2 py-1 rounded bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700">
                                                    {{ __('messages.download') }}
                                                </a>
                                                <button type="button"
                                                        @click="$dispatch('confirm-delete-document', { formId: 'delete-doc-{{ $doc->uuid }}' })"
                                                        class="px-2 py-1 rounded bg-red-600 hover:bg-red-700 text-white">
                                                    {{ __('messages.delete') }}
                                                </button>
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>

                        <div class="pt-4 border-t border-gray-200/50 dark:border-gray-700/50 flex justify-between items-center gap-3">
                            <!-- Back Button -->
                            <x-secondary-button onclick="window.history.back()">
                                <x-heroicon-s-arrow-left class="w-4 h-4 mr-2" />
                                {{ __('messages.back') }}
                            </x-secondary-button>

                            <!-- Submit Button -->
                            <x-primary-button>
                                <x-heroicon-s-bookmark class="w-4 h-4 mr-2" />
                                {{ __('messages.save_asset') }}
                            </x-primary-button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    {{-- Standalone delete forms & confirmation dialog outside the main PUT form --}}
    @if ($asset->documents->isNotEmpty())
        <div x-data="{
                targetFormId: null,
                openDialog(detail) {
                    this.targetFormId = detail.formId;
                    document.getElementById('delete_document_modal')?.showModal();
                },
                confirmDeleteRow() {
                    document.getElementById('delete_document_modal')?.close();
                    if (this.targetFormId) {
                        document.getElementById(this.targetFormId)?.submit();
                    }
                },
                cancelDeleteRow() {
                    this.targetFormId = null;
                    document.getElementById('delete_document_modal')?.close();
                }
             }"
             @confirm-delete-document.window="openDialog($event.detail)">
            @foreach ($asset->documents as $doc)
                <form id="delete-doc-{{ $doc->uuid }}"
                      action="{{ route('assets.documents.destroy', [$asset, $doc]) }}"
                      method="POST"
                      class="hidden">
                    @csrf
                    @method('DELETE')
                </form>
            @endforeach

            <x-confirm-dialog
                id="delete_document_modal"
                :title="__('messages.delete_document')"
                :message="__('messages.delete_document_confirm')"
            />
        </div>
    @endif
</x-app-layout>
