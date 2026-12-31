<?php

namespace App\Http\Controllers;

use App\Models\Contacto;
use App\Support\OrderAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class SendPedidoController extends Controller
{
    public function sendReactEmail(Request $request)
    {
        OrderAccess::currentCustomer($request);
        $data = $request->validate([
            'html' => 'required|string|max:200000',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|mimes:pdf,jpg,jpeg,png,webp|extensions:pdf,jpg,jpeg,png,webp|max:10240',
        ]);
        $htmlContent = $data['html']; // Mantener el formato del pedido empresarial.
        $attachments = $request->file('attachments'); // Recibe los archivos adjuntos
        $contactInfo = Contacto::first()->mail;

        Mail::send([], [], function ($message) use ($htmlContent, $attachments, $contactInfo) {
            $message->to($contactInfo)
                ->subject('Correo de Pedido')
                ->html($htmlContent);

            // Adjuntar archivos si existen
            if ($attachments) {
                foreach ($attachments as $file) {
                    $message->attach($file->getRealPath(), [
                        'as' => $file->getClientOriginalName(),
                        'mime' => $file->getMimeType(),
                    ]);
                }
            }
        });

        return response()->json(['message' => 'Correo enviado con éxito']);
    }
}
