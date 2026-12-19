@php($terms = json_decode(file_get_contents(resource_path('data/estimate-terms.json')), true, flags: JSON_THROW_ON_ERROR))
<p>{{ $terms['pricing'] }}</p>
@if (empty($additionalCharges))
    <p>{{ $terms['additionalCharges'] }}</p>
@endif
