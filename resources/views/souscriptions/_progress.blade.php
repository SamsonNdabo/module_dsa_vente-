@php
    $wizardSteps = [
        1 => ['label' => 'Client',        'icon' => 'fa-user'],
        2 => ['label' => 'Consentements', 'icon' => 'fa-file-signature'],
        3 => ['label' => 'Souscription',  'icon' => 'fa-shopping-basket'],
        4 => ['label' => 'KYC',           'icon' => 'fa-id-card'],
        5 => ['label' => 'Terminé',       'icon' => 'fa-check'],
    ];
@endphp

<ol class="flex items-center justify-between">
    @foreach ($wizardSteps as $n => $data)
        <li class="flex-1 flex items-center
                   {{ !$loop->last ? "after:content-[''] after:flex-1 after:h-0.5 after:mx-2" : '' }}"
            :class="step > {{ $n }} ? 'after:bg-emerald-500' : 'after:bg-gray-200'">

            <span class="flex items-center justify-center w-10 h-10 rounded-full text-sm font-bold shrink-0 transition-all"
                :class="{
                    'bg-emerald-500 text-white': step > {{ $n }},
                    'bg-indigo-600 text-white ring-4 ring-indigo-100': step === {{ $n }},
                    'bg-gray-200 text-gray-500': step < {{ $n }},
                }">
                <template x-if="step > {{ $n }}">
                    <i class="fas fa-check"></i>
                </template>
                <template x-if="step <= {{ $n }}">
                    <span>{{ $n }}</span>
                </template>
            </span>

            <div class="ml-3 hidden md:block">
                <p class="text-xs uppercase tracking-wide"
                   :class="step === {{ $n }} ? 'text-indigo-600 font-semibold' :
                          (step > {{ $n }} ? 'text-emerald-600 font-semibold' : 'text-gray-400')">
                    Étape {{ $n }}
                </p>
                <p class="text-sm font-medium"
                   :class="step === {{ $n }} ? 'text-gray-900' :
                          (step > {{ $n }} ? 'text-emerald-700' : 'text-gray-500')">
                    {{ $data['label'] }}
                </p>
            </div>
        </li>
    @endforeach
</ol>