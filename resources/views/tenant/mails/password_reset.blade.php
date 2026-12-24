@php
    $companyName = $company->trade_name ?? config('app.name');
    $minutes = (int) config('auth.passwords.users.expire', 60);
    $mail = $message ?? null;
    $image = static function ($filename) use ($mail) {
        $path = 'images/password-reset/' . $filename . '.png';
        return $mail ? $mail->embed(public_path($path)) : asset($path);
    };
    $logo = !empty($logoPath) && is_file($logoPath)
        ? ($mail ? $mail->embed($logoPath) : $logoSrc)
        : $image('benahia');
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Recuperar contraseña</title>
    <style>
        @media only screen and (max-width: 600px) {
            .wrapper { padding: 16px 10px !important; }
            .header { padding: 20px 16px !important; }
            .logo { max-width: 110px !important; }
            .security { font-size: 12px !important; }
            .content { padding: 24px 18px 0 !important; }
            .illustration { width: 75% !important; max-width: 260px !important; }
            .content h1 { font-size: 27px !important; line-height: 32px !important; }
            .button { font-size: 16px !important; padding: 16px 6px !important; }
        }
    </style>
</head>
<body style="margin:0; padding:0; background:#f1f4f9; -webkit-text-size-adjust:100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f1f4f9">
    <tr>
        <td class="wrapper" align="center" style="padding:38px 16px;">
            <!--[if mso]><table role="presentation" width="640" align="center"><tr><td><![endif]-->
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff"
                   style="max-width:640px; margin:auto; border-radius:22px; box-shadow:0 10px 35px rgba(35,60,96,.07); font-family:Figtree, Arial, sans-serif; color:#31435c;">
                <tr>
                    <td class="header" style="padding:26px 44px;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td width="44%" valign="middle">
                                    <img class="logo" src="{{ $logo }}" width="149" alt="{{ $companyName }}"
                                         style="display:block; border:0; max-width:100%; height:auto; max-height:72px; object-fit:contain; object-position:left;">
                                </td>
                                <td class="security" align="right" valign="middle" style="font-size:15px; line-height:20px; color:#536887;">
                                    <img src="{{ $image('candado') }}" alt="" width="20" height="20" style="vertical-align:middle; margin-right:5px;">
                                    Seguridad de la cuenta
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
                <tr>
                    <td align="center" bgcolor="#f7f9fc" style="padding:20px 0;">
                        <img class="illustration" src="{{ $image('equipo') }}" width="306" alt=""
                             style="display:block; border:0; max-width:100%; height:auto;">
                    </td>
                </tr>
                <tr>
                    <td class="content" align="center" style="padding:30px 49px 0; font-size:16px; line-height:24px; overflow-wrap:anywhere;">
                        {{ $companyName }}
                        <h1 style="margin:6px 0 14px; font-size:35px; line-height:42px; letter-spacing:-1.1px; color:#31435c;">
                            Restablecer contraseña
                        </h1>
                        <p style="margin:0 auto 25px; max-width:472px; font-size:17px; line-height:26px; text-wrap:balance;">
                            Recibimos una solicitud para cambiar tu contraseña de SAB. Si fuiste tú, crea una nueva con este enlace.
                        </p>
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td align="center" bgcolor="#2d5bb9" style="border-radius:12px; mso-padding-alt:18px 12px; box-shadow:0 6px 14px rgba(33,87,194,.1);">
                                    <a class="button" href="{{ $url }}" style="display:block; padding:18px 12px; color:#ffffff; text-decoration:none; font-size:18px; line-height:24px; font-weight:600;">
                                        Restablecer contraseña
                                        <img src="{{ $image('flecha') }}" alt="" width="20" height="20" style="vertical-align:middle; border:0; margin-left:9px;">
                                    </a>
                                </td>
                            </tr>
                        </table>
                        <p style="margin:21px 0 28px; color:#435675;">
                            <img src="{{ $image('reloj') }}" width="20" height="20" alt="" style="vertical-align:middle; margin-right:5px;">
                            Este enlace vence en <strong>{{ $minutes }} {{ $minutes === 1 ? 'minuto' : 'minutos' }}.</strong>
                        </p>
                        <p style="margin:0; padding:21px 0 26px; border-top:1px solid #e4ebf6; font-size:15.5px; line-height:23px; color:#53647b;">
                            Si no solicitaste este cambio, puedes ignorar este correo.<br>
                            Tu contraseña seguirá siendo la misma.
                        </p>
                    </td>
                </tr>
            </table>
            <!--[if mso]></td></tr></table><![endif]-->
        </td>
    </tr>
</table>
</body>
</html>
