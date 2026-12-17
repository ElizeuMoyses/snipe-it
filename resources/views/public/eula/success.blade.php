@extends('layouts.public')

@section('title', 'Assinatura Concluída')

@section('content')
{{-- Success indicator --}}
<div class="step-progress">
    <div class="progress">
        <div class="progress-bar progress-bar-success" role="progressbar" style="width: 100%">
            Processo Concluído
        </div>
    </div>
    <div class="text-center">
        <small class="text-muted">Validação de Dados &rarr; Visualização do Termo &rarr; Assinatura Digital &rarr; <strong>Concluído</strong></small>
    </div>
</div>

{{-- Success content --}}
<div class="panel panel-success">
    <div class="panel-heading">
        <h3 class="panel-title text-center">
            <i class="fa fa-check-circle"></i>
            Assinatura Realizada com Sucesso!
        </h3>
    </div>
    <div class="panel-body text-center">
        <div class="success-icon">
            <i class="fa fa-check-circle fa-5x text-success"></i>
        </div>
        
        <h4 class="text-success">Termo já assinado</h4>
        @if($verified)
            <p>Assinatura registrada em
                <strong>{{ $acceptance->accepted_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i:s') }}</strong>
                (horário de Brasília).
            </p>
            <p>Registro #{{ $acceptance->id }}</p>
            <a class="btn btn-primary btn-lg" href="{{ route('eula.sign.pdf', $token) }}">
                <i class="fa fa-download"></i> Baixar termo assinado (PDF)
            </a>
            <p class="help-block">Guarde este link para baixar outra cópia quando precisar.</p>
        @else
            <p>Não é preciso assinar novamente. Confirme seus dados para baixar o PDF.</p>
            @if($errors->any())
                <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
            @endif
            <form class="text-left" method="POST" action="{{ route('eula.sign.validate', $token) }}">
                @csrf
                <div class="form-group">
                    <label for="cpf">CPF</label>
                    <input class="form-control" id="cpf" name="cpf" inputmode="numeric" maxlength="14" required>
                </div>
                <div class="form-group">
                    <label for="full_name">Nome completo</label>
                    <input class="form-control" id="full_name" name="full_name" autocomplete="name" required>
                </div>
                <button class="btn btn-primary btn-lg" type="submit">Confirmar dados</button>
            </form>
        @endif
    </div>
</div>

<div class="text-center" style="margin-top: 20px;">
    <p class="text-muted">
        <small>
            <i class="fa fa-shield"></i>
            Este processo foi concluído com segurança e está registrado no sistema.
        </small>
    </p>
</div>
@endsection

@push('css')
<style>
.success-icon {
    margin: 20px 0;
}


/* Garantir que o container esteja sempre centralizado */
.eula-container {
    margin-left: auto !important;
    margin-right: auto !important;
}

@media (max-width: 768px) {
    .success-icon .fa {
        font-size: 3em !important;
    }
    
    .btn-lg {
        font-size: 16px;
        padding: 12px 20px;
        width: 100%;
        margin-bottom: 10px;
    }
    
    .btn-lg {
        white-space: normal;
    }
    .panel-body {
        padding: 20px 15px;
    }
}

@media (min-width: 769px) {
    /* Garantir alinhamento correto no desktop */
    .panel {
        margin: 0 auto;
    }
    
    .success-icon .fa {
        font-size: 4em;
    }
}
</style>
@endpush
