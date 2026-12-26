@props([
    'name',
    'id' => null,
    'label' => '',
    'value' => '',
    'options' => [],
    'placeholder' => '',
    'required' => false,
])

@php
    $inputId = $id ?? $name;
    $initialValue = old($name, $value ?? '');
    $optionList = collect($options)->values();
@endphp

<div
    x-data="{
        open: false,
        val: @js((string) $initialValue),
        allOptions: @js($optionList),
        get filteredOptions() {
            const q = (this.val || '').trim().toLowerCase();
            if (!q) return this.allOptions.slice(0, 30);
            return this.allOptions.filter(opt => String(opt).toLowerCase().includes(q)).slice(0, 30);
        },
        selectOption(item) {
            this.val = item;
            this.open = false;
        }
    }"
    @click.outside="open = false"
    class="relative"
>
    @if ($label !== '')
        <x-input-label :for="$inputId" :value="$label" />
    @endif

    <div class="relative mt-1">
        <input
            type="text"
            id="{{ $inputId }}"
            name="{{ $name }}"
            x-model="val"
            @focus="open = true"
            @input="open = true"
            @keydown.escape="open = false"
            autocomplete="off"
            @if($required) required @endif
            placeholder="{{ $placeholder }}"
            {{ $attributes->merge(['class' => 'block w-full pr-10 text-base sm:text-sm rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900/50 dark:text-gray-100 shadow-sm focus:ring-accent focus:border-accent placeholder-gray-400 dark:placeholder-gray-500']) }}
        />
        <button
            type="button"
            @click="open = !open"
            aria-label="Toggle {{ $label ?: $name }} suggestions"
            class="absolute inset-y-0 right-0 flex items-center px-3 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200"
        >
            <svg class="w-4 h-4 transition-transform duration-150" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
            </svg>
        </button>
    </div>

    <ul
        x-show="open && filteredOptions.length > 0"
        x-cloak
        role="listbox"
        class="absolute z-30 mt-1 w-full max-h-56 overflow-y-auto rounded-md bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 shadow-lg divide-y divide-gray-100 dark:divide-gray-700/50"
    >
        <template x-for="item in filteredOptions" :key="item">
            <li>
                <button
                    type="button"
                    @mousedown.prevent="selectOption(item)"
                    @click="selectOption(item)"
                    x-text="item"
                    class="w-full text-left px-3 py-2.5 text-sm text-gray-800 dark:text-gray-100 hover:bg-indigo-50 dark:hover:bg-gray-700 active:bg-indigo-100 dark:active:bg-gray-600"
                ></button>
            </li>
        </template>
    </ul>

    <div class="min-h-[1.25rem] mt-1">
        <x-input-error :messages="$errors->get($name)" />
    </div>
</div>
