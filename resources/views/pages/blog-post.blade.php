@extends('layouts.app')

@section('title', $post->meta_title ?? $post->title)
@section('description', $post->meta_description ?? '')

@section('canonical')
<link rel="canonical" href="{{ url('/blog/' . $post->slug) }}">
@endsection

@section('breadcrumbs')
<x-ui.breadcrumbs :items="[
    ['url' => url('/'),     'label' => 'Главная'],
    ['url' => url('/blog'), 'label' => 'Блог'],
    ['label' => $post->h1 ?? $post->title],
]"/>
@endsection

@section('schema')
@php
    $articleSchema = [
        '@context'         => 'https://schema.org',
        '@type'            => 'Article',
        'headline'         => $post->h1 ?? $post->title,
        'description'      => $post->meta_description ?? '',
        'datePublished'    => $post->published_at?->toAtomString(),
        'dateModified'     => $post->updated_at?->toAtomString() ?? $post->published_at?->toAtomString(),
        'url'              => url('/blog/' . $post->slug),
        'author'           => ['@type' => 'Organization', 'name' => 'Autohimiki.kz'],
        'publisher'        => [
            '@type' => 'Organization',
            'name'  => 'Autohimiki.kz',
            'url'   => url('/'),
        ],
        'inLanguage'       => 'ru-KZ',
    ];
    if ($post->cover_image) {
        $articleSchema['image'] = asset('storage/' . $post->cover_image);
    }
@endphp
<script type="application/ld+json">
{!! json_encode($articleSchema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) !!}
</script>
@endsection

@section('content')
<article class="container mx-auto px-4 py-8 max-w-4xl">
    <h1 class="text-3xl font-bold mb-4">{{ $post->h1 ?? $post->title }}</h1>

    @if($post->published_at)
        <time class="block text-sm text-gray-500 mb-6" datetime="{{ $post->published_at->toDateString() }}">
            {{ $post->published_at->format('d.m.Y') }}
        </time>
    @endif

    @if($post->cover_image)
        <img class="w-full rounded mb-8" src="{{ asset('storage/' . ($post->cover_image_webp ?? $post->cover_image)) }}" alt="{{ $post->title }}">
    @endif

    <div class="prose max-w-none">
        {!! $post->content ?? $post->body ?? '' !!}
    </div>

    @if($post->products->isNotEmpty())
        <h2 class="text-2xl font-semibold mt-10 mb-4">Related products</h2>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach($post->products as $product)
                <x-product.card :product="$product" />
            @endforeach
        </div>
    @endif
</article>
@endsection
