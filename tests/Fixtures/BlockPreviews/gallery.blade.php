{{-- The preview an app might ship for a gallery: every picked image, straight from the block's data. --}}
@foreach ((array) ($images ?? []) as $row)
    <img src="{{ \Mmoollllee\Cms\Support\AssetUrlResolver::resolve($row['image'] ?? null) }}" alt="">
@endforeach
