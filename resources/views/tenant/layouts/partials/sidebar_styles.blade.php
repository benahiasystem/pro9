<tenant-configurations-visual :sab-pwa="{{ \App\Http\Middleware\SabPwaWeb::requested(request()) ? 'true' : 'false' }}"
                              :visual="{{ json_encode($visual) }}"
                              :type-user="{{json_encode(Auth::user()->type)}}"></tenant-configurations-visual>

