@extends('layouts.app')
@section('title', 'Pratinjau '.$title.' | Kafe Kaleng')

@section('content')
<x-page-head title="Pratinjau" :script="$title">
    <a href="{{ $backUrl }}" class="btn btn-line btn-sm">Kembali</a>
    <a href="{{ $downloadUrl }}" class="btn btn-dark btn-sm">Unduh PDF</a>
</x-page-head>

<div class="mt-6" style="border:1px solid #e2d3c1;background:#efe9e1;">
    <object data="{{ $pdfUrl }}#view=FitH" type="application/pdf" aria-label="Pratinjau PDF {{ $title }}" style="display:block;width:100%;height:78vh;min-height:30rem;">
        {{-- Cadangan untuk peramban (mis. beberapa ponsel) yang tidak bisa menampilkan PDF di dalam halaman --}}
        <div style="padding:2.5rem 1.5rem;text-align:center;">
            <p class="muted">Peramban Anda tidak bisa menampilkan pratinjau PDF di halaman ini.</p>
            <div class="mt-5 flex flex-wrap items-center justify-center gap-2">
                <a href="{{ $pdfUrl }}" target="_blank" rel="noopener" class="btn btn-line">Buka pratinjau di tab baru</a>
                <a href="{{ $downloadUrl }}" class="btn btn-dark">Unduh PDF</a>
            </div>
        </div>
    </object>
</div>

@endsection
