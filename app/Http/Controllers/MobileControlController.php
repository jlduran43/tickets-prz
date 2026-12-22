<?php
namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Venta;
use App\Models\TicketOfflineScan;
use App\Services\OfflineAuthSigner;
use App\Services\TicketOfflineSigner;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class MobileControlController extends Controller
{
    private function user(Request $request): User
    {
        $user=$request->user();
        $device=(string)$request->header('X-Device-Id');
        abort_unless($user && $user->rol==='CONTROL' && $user->activo && $user->tokenCan('control:access')
            && $device!=='' && $user->currentAccessToken()->name==='android-control:'.$device,403);
        return $user;
    }
    public function login(Request $request): JsonResponse
    {
        $data=$request->validate(['email'=>'required|email','password'=>'required|string|max:255','device_id'=>'required|uuid']);
        $user=User::where('email',$data['email'])->first();
        if (!$user || !Hash::check($data['password'],$user->password) || !$user->activo || $user->rol!=='CONTROL') {
            return response()->json(['ok'=>false,'mensaje'=>'Credenciales o usuario CONTROL no autorizado.'],401);
        }
        $name='android-control:'.$data['device_id'];
        $user->tokens()->where('name',$name)->delete();
        $token=$user->createToken($name,['control:access'],now()->addDays(7))->plainTextToken;
        return response()->json(['ok'=>true,'token'=>$token,'user'=>['id'=>$user->id,'name'=>$user->name,'email'=>$user->email,'role'=>'CONTROL'],'server_time'=>now()->timestamp]);
    }
    public function keys(Request $request): JsonResponse
    {
        $this->user($request);
        $ticket=public_path('offline/ticket_public.pem'); $permit=config('offline.public_key');
        if (!is_file($ticket) || !is_file($permit)) {return response()->json(['ok'=>false,'mensaje'=>'Claves públicas no habilitadas.'],503);}
        return response()->json(['ok'=>true,'ticket_key'=>file_get_contents($ticket),'permit_key'=>file_get_contents($permit),'server_time'=>now()->timestamp]);
    }
    public function logout(Request $request): JsonResponse
    {
        $this->user($request)->currentAccessToken()->delete();
        return response()->json(['ok'=>true]);
    }
    public function permit(Request $request, OfflineAuthSigner $signer): JsonResponse
    {
        $user=$this->user($request);$permit=$signer->generarPermiso($user,(string)$request->header('X-Device-Id'));
        return response()->json(['ok'=>true,'permit'=>$permit['permit'],'expires_at'=>$permit['expires_at'],'server_time'=>now()->timestamp]);
    }
    public function validateTicket(Request $request, TicketOfflineSigner $signer): JsonResponse {return $this->process($request,$signer,false);}
    public function sync(Request $request, TicketOfflineSigner $signer): JsonResponse {return $this->process($request,$signer,true);}
    private function validPermit(string $permit, User $user, string $device, Carbon $scan): bool
    {
        $parts=explode('.',$permit);
        if (count($parts)!==3 || $parts[0]!=='PRZAUTH1' || !is_file(config('offline.public_key'))) {return false;}
        $decode=fn(string $part)=>preg_match('/^[A-Za-z0-9_-]+$/D',$part)?base64_decode(strtr($part,'-_','+/'),true):false;
        $json=$decode($parts[1]);$sig=$decode($parts[2]);
        if ($json===false || $sig===false) {return false;}
        $key=openssl_pkey_get_public(file_get_contents(config('offline.public_key')));
        if (!$key || openssl_verify($parts[1],$sig,$key,OPENSSL_ALGO_SHA256)!==1) {return false;}
        $p=json_decode($json,true);
        return is_array($p) && ($p['v']??null)===1 && ($p['user_id']??null)===$user->id && ($p['role']??null)==='CONTROL'
            && ($p['device_id']??null)===$device && is_int($p['iat']??null) && is_int($p['exp']??null)
            && $scan->timestamp >= $p['iat'] && $scan->timestamp <= $p['exp'];
    }
    private function process(Request $request, TicketOfflineSigner $signer, bool $offline): JsonResponse
    {
        $user=$this->user($request);
        $data=$request->validate(['scan_uuid'=>'required|uuid','signed_qr'=>'required|string|max:8192',
            'scanned_at'=>$offline?'required|date':'nullable|date','permit'=>$offline?'required|string|max:8192':'nullable|string|max:8192']);
        $device=(string)$request->header('X-Device-Id');$scan=$offline?Carbon::parse($data['scanned_at']):now();
        if ($offline && (!$this->validPermit($data['permit'],$user,$device,$scan) || $scan->gt(now()->addMinutes(5)))) {
            return response()->json(['ok'=>false,'estado'=>'PERMISO_INVALIDO','mensaje'=>'Permiso offline o fecha inválidos.'],403);
        }
        $p=$signer->verificar($data['signed_qr']);
        if (!$p || ($p['v']??null)!==1 || !is_int($p['id']??null) || !is_string($p['folio']??null) || !is_string($p['token']??null) || !is_int($p['iat']??null) || !is_int($p['exp']??null)) {
            return response()->json(['ok'=>false,'estado'=>'FIRMA_INVALIDA','mensaje'=>'QR firmado inválido.'],422);
        }
        $hash=hash('sha256',$data['signed_qr']);
        return DB::transaction(function () use ($data,$p,$user,$device,$scan,$offline,$hash) {
            DB::table('ticket_offline_scans')->insertOrIgnore(['scan_uuid'=>$data['scan_uuid'],'token_ticket'=>$p['token'],'device_id'=>$device,'scanned_at'=>$scan,'received_at'=>now(),'resultado'=>'PROCESSING','payload'=>json_encode(['fingerprint'=>$hash,'user_id'=>$user->id]),'created_at'=>now(),'updated_at'=>now()]);
            $record=TicketOfflineScan::where('scan_uuid',$data['scan_uuid'])->lockForUpdate()->firstOrFail();
            $stored=$record->payload;
            if (($stored['fingerprint']??null)!==$hash || ($stored['user_id']??null)!==$user->id || $record->device_id!==$device) {return response()->json(['ok'=>false,'estado'=>'UUID_CONFLICTO'],409);}
            if (isset($stored['response'])) {
                $result=$stored['response'];if ($result['ok']) {$result['estado']=$offline?'YA_SINCRONIZADO':'VALIDO';$result['repetido']=true;}
                return response()->json($result,$stored['http_status']);
            }
            $venta=Venta::whereKey($p['id'])->lockForUpdate()->first();
            $status=422;$result=['ok'=>false,'estado'=>'INVALIDO','mensaje'=>'Ticket no pagado o inexistente.'];
            if ($venta && $venta->estado==='PAGADA' && $venta->pagada_at && $venta->token_ticket===$p['token'] && $venta->folio===$p['folio']) {
                $expires=$venta->pagada_at->copy()->addMonthsNoOverflow(3);
                if ($p['iat']!==$venta->pagada_at->timestamp || $p['exp']!==$expires->timestamp) {$result=['ok'=>false,'estado'=>'DATOS_INVALIDOS','mensaje'=>'Fechas del QR no coinciden.'];}
                elseif ($scan->lt($venta->pagada_at) || $scan->gt($expires)) {$result=['ok'=>false,'estado'=>'VENCIDO','mensaje'=>'Ticket fuera de vigencia.'];}
                elseif ($venta->validada_at) {$status=409;$result=['ok'=>false,'estado'=>'YA_UTILIZADO','mensaje'=>'Ticket utilizado.','validada_at'=>$venta->validada_at->toIso8601String()];}
                else {$venta->update(['validada_at'=>$scan,'validada_por'=>$user->id]);$status=200;$result=['ok'=>true,'estado'=>$offline?'SINCRONIZADO':'VALIDO','mensaje'=>'Ingreso registrado.','validada_at'=>$scan->toIso8601String()];}
                $result+=['folio'=>$venta->folio,'personas'=>$venta->cantidad_personas];
            }
            $record->forceFill(['venta_id'=>$venta?->id,'resultado'=>$result['estado'],'payload'=>['fingerprint'=>$hash,'user_id'=>$user->id,'response'=>$result,'http_status'=>$status]])->save();
            return response()->json($result,$status);
        });
    }
    public function history(Request $request): JsonResponse
    {
        $this->user($request);
        return response()->json(['ok'=>true,'items'=>Venta::whereNotNull('validada_at')->orderByDesc('validada_at')->limit(100)->get(['folio','cantidad_personas','validada_at','validada_por'])]);
    }
}
