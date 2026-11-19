@extends('dsa.wizard.layout')

@section('content')
    @include('dsa.wizard.steps._progress', ['step' => $step])

    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 md:p-8">
        @switch($step)
            @case(1)
                @include('dsa.wizard.steps.step1-client')
                @break
            @case(2)
                @include('dsa.wizard.steps.step2-consent', ['clientId' => $clientId])
                @break
            @case(3)
                @include('dsa.wizard.steps.step3-souscription', ['clientId' => $clientId])
                @break
            @case(4)
                @include('dsa.wizard.steps.step4-kyc', ['clientId' => $clientId, 'demandeId' => $demandeId])
                @break
            @case(5)
                @include('dsa.wizard.steps.step5-done', ['resultat' => $resultat])
                @break
        @endswitch
    </div>
@endsection