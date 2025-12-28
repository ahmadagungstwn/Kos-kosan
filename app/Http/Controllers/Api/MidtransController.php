<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Twilio\Rest\Client;

class MidtransController extends Controller
{
    public function callback(Request $request)
    {
        // 1. Validasi signature Midtrans
        $serverKey = config('midtrans.serverKey');
        $signature = hash(
            'sha512',
            $request->order_id .
                $request->status_code .
                $request->gross_amount .
                $serverKey
        );

        if ($signature !== $request->signature_key) {
            Log::warning('Invalid Midtrans signature', $request->all());
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        // 2. Ambil transaksi
        $transaction = Transaction::where('code', $request->order_id)->first();

        if (!$transaction) {
            Log::error('Transaction not found', ['order_id' => $request->order_id]);
            return response()->json(['message' => 'Transaction not found'], 404);
        }

        // 3. Update status pembayaran
        if (in_array($request->transaction_status, ['capture', 'settlement'])) {
            $transaction->update(['payment_status' => 'success']);

            // 4. Format nomor WhatsApp (FIX BUG FORMAT)
            $phone = trim($transaction->phone_number);

            if (str_starts_with($phone, '0')) {
                $phone = '+62' . substr($phone, 1);
            } elseif (str_starts_with($phone, '62')) {
                $phone = '+' . $phone;
            } elseif (!str_starts_with($phone, '+')) {
                $phone = '+' . $phone;
            }

            // 5. Kirim WhatsApp via Twilio
            try {
                $twilio = new Client(
                    config('twilio.twilio_sid'),
                    config('twilio.twilio_token')
                );

                $message =
                    "Halo, {$transaction->name} 👋\n\n" .
                    "Pembayaran Anda *BERHASIL* 🎉\n" .
                    "Kode Booking: *{$transaction->code}*\n" .
                    "Total: Rp " . number_format($transaction->total_amount, 0, ',', '.') . "\n\n" .
                    "🏠 Kos: {$transaction->boardingHouse->name}\n" .
                    "📍 Alamat: {$transaction->boardingHouse->address}\n" .
                    "📅 Mulai: " . date('d-m-Y', strtotime($transaction->start_date)) . "\n\n" .
                    "Terima kasih telah menggunakan aplikasi kami 🙏";

                $twilio->messages->create(
                    "whatsapp:$phone",
                    [
                        'from' => 'whatsapp:+14155238886',
                        'body' => $message,
                    ]
                );

                Log::info('WhatsApp sent', [
                    'to' => $phone,
                    'transaction_id' => $transaction->id
                ]);
            } catch (\Exception $e) {
                Log::error('Twilio WhatsApp failed', [
                    'error' => $e->getMessage(),
                    'phone' => $phone,
                    'transaction_id' => $transaction->id
                ]);
            }
        } elseif ($request->transaction_status === 'cancel') {
            $transaction->update(['payment_status' => 'canceled']);
        } elseif ($request->transaction_status === 'deny') {
            $transaction->update(['payment_status' => 'failed']);
        } elseif ($request->transaction_status === 'expire') {
            $transaction->update(['payment_status' => 'expired']);
        } else {
            $transaction->update(['payment_status' => 'pending']);
        }

        // 6. Midtrans HARUS dapat response 200
        return response()->json(['message' => 'Callback processed'], 200);
    }
}
