@if ($logo)
    @php($size = \App\Fiscal\Documents\PrintFormat::logoBox($logo))
    <img src="{{ $logo }}" style="width: {{ $size['width'] }}mm; height: {{ $size['height'] }}mm;" alt="">
@elseif (empty($preview))
    @php($name = $company['trade_name'] ?: $company['legal_name'])
    <span class="issuer-name" style="font-size: {{ mb_strlen($name) > 46 ? '11pt' : '15pt' }};">{{ \Illuminate\Support\Str::limit($name, 78) }}</span>
@else
    &nbsp;
@endif
