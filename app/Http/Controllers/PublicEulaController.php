<?php

namespace App\Http\Controllers;

use App\Models\CheckoutAcceptance;
use App\Models\User;
use App\Models\Asset;
use App\Models\License;
use App\Models\LicenseSeat;
use App\Models\Accessory;
use App\Models\Component;
use App\Models\Consumable;
use App\Models\Actionlog;
use App\Rules\ValidCpf;
use App\Services\CheckoutAcceptanceFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class PublicEulaController extends Controller
{
    public function __construct()
    {
        // Verificar HTTPS em produção (desabilitado temporariamente para debug)
        /*
        if (app()->environment('production') && !request()->secure()) {
            Log::warning('HTTPS required for EULA signing in production', [
                'ip' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'url' => request()->fullUrl()
            ]);
            abort(403, 'HTTPS é obrigatório para assinatura de termos.');
        }
        */
    }

    /**
     * Show Step 1: Data validation form
     */
    public function showStep1($token)
    {
        try {
            if ($signed = $this->signedAcceptance($token)) {
                return $this->receipt($signed, $token);
            }

            $acceptance = $this->validateToken($token);
            
            if (!$acceptance) {
                Log::warning('Invalid token access attempt', [
                    'token' => substr($token, 0, 8) . '...',
                    'ip' => request()->ip(),
                    'user_agent' => request()->userAgent()
                ]);

                return view('public.eula.error', [
                    'errorType' => 'invalid_token',
                    'message' => 'Link inválido ou expirado.'
                ]);
            }

            // Check if blocked
            if ($acceptance->isBlocked()) {
                Log::warning('Blocked token access attempt', [
                    'token' => substr($token, 0, 8) . '...',
                    'checkout_acceptance_id' => $acceptance->id,
                    'failed_attempts' => $acceptance->failed_attempts,
                    'blocked_until' => $acceptance->blocked_until,
                    'ip' => request()->ip(),
                    'user_agent' => request()->userAgent()
                ]);

                $blockDuration = config('eula.block_duration_minutes', 30);
                return view('public.eula.error', [
                    'errorType' => 'blocked',
                    'message' => "Muitas tentativas incorretas. Tente novamente em {$blockDuration} minutos."
                ]);
            }

            $user = $acceptance->assignedTo;

            // Log de acesso bem-sucedido
            Log::info('EULA Step 1 access successful', [
                'checkout_acceptance_id' => $acceptance->id,
                'user_id' => $user->id,
                'user_name' => $user->getFullNameAttribute(),
                'ip' => request()->ip()
            ]);

            // Registrar no actionlog do Snipe-IT
            $this->logAction($acceptance, 'eula_step1_access', 'Acesso à etapa 1 de assinatura de EULA');
            
            $masked_cpf = $this->maskCpf($user->employee_num);
            $masked_name = $this->maskName($user->first_name . ' ' . $user->last_name);

            return view('public.eula.step1', [
                'token' => $token,
                'user' => $user,
                'acceptance' => $acceptance,
                'masked_cpf' => $masked_cpf,
                'masked_name' => $masked_name
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error in showStep1', [
                'token' => substr($token, 0, 8) . '...',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'ip' => request()->ip()
            ]);

            return view('public.eula.error', [
                'errorType' => 'system_error',
                'message' => 'Erro interno do sistema.'
            ]);
        }
    }

    /**
     * Validate Step 1: Process CPF and name validation
     */
    public function validateStep1(Request $request, $token)
    {
        try {
            Log::info('EULA Step 1 validation attempt', [
                'token' => substr($token, 0, 8) . '...',
                'ip' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'cpf_provided' => !empty($request->cpf),
                'name_provided' => !empty($request->full_name)
            ]);

            $acceptance = $this->signedAcceptance($token) ?? $this->validateToken($token);
            
            if (!$acceptance) {
                Log::warning('Invalid token in validation step', [
                    'token' => substr($token, 0, 8) . '...',
                    'ip' => request()->ip()
                ]);

                return redirect()->route('eula.sign.step1', $token)
                    ->withErrors(['token' => 'Link inválido ou expirado.']);
            }

            // Check if blocked
            if ($acceptance->isBlocked()) {
                Log::warning('Blocked token validation attempt', [
                    'token' => substr($token, 0, 8) . '...',
                    'checkout_acceptance_id' => $acceptance->id,
                    'failed_attempts' => $acceptance->failed_attempts,
                    'blocked_until' => $acceptance->blocked_until,
                    'ip' => request()->ip()
                ]);

                $blockDuration = config('eula.block_duration_minutes', 30);
                return view('public.eula.error', [
                    'errorType' => 'blocked',
                    'message' => "Muitas tentativas incorretas. Tente novamente em {$blockDuration} minutos."
                ]);
            }

            $request->validate([
                'cpf' => ['required', 'string', new ValidCpf()],
                'full_name' => 'required|string|min:3|max:255'
            ]);

            $user = $acceptance->assignedTo;
            
            // Validate user data using the dedicated method
            $validationResult = $this->validateUserData($request->cpf, $request->full_name, $user);
            
            if (!$validationResult['valid']) {
                Log::warning('User data validation failed', [
                    'token' => substr($token, 0, 8) . '...',
                    'checkout_acceptance_id' => $acceptance->id,
                    'user_id' => $user->id,
                    'errors' => $validationResult['errors'],
                    'current_failed_attempts' => $acceptance->failed_attempts,
                    'ip' => request()->ip()
                ]);

                $acceptance->incrementFailedAttempts();

                // Registrar tentativa inválida no actionlog
                $this->logAction($acceptance, 'eula_validation_failed', 'Tentativa de validação de dados inválida');
                
                // Check if user is now blocked after incrementing attempts
                if ($acceptance->isBlocked()) {
                    Log::warning('Token blocked after failed validation attempts', [
                        'token' => substr($token, 0, 8) . '...',
                        'checkout_acceptance_id' => $acceptance->id,
                        'total_failed_attempts' => $acceptance->failed_attempts,
                        'blocked_until' => $acceptance->blocked_until,
                        'ip' => request()->ip()
                    ]);

                    // Registrar bloqueio no actionlog
                    $this->logAction($acceptance, 'eula_token_blocked', 'Token bloqueado por excesso de tentativas inválidas');

                    $blockDuration = config('eula.block_duration_minutes', 30);
                    return view('public.eula.error', [
                        'errorType' => 'blocked',
                        'message' => "Muitas tentativas incorretas. Tente novamente em {$blockDuration} minutos."
                    ]);
                }
                
                return redirect()->route('eula.sign.step1', $token)
                    ->withErrors($validationResult['errors']);
            }

            // Reset failed attempts on successful validation
            $acceptance->failed_attempts = 0;
            $acceptance->blocked_until = null;
            $acceptance->save();

            Log::info('EULA Step 1 validation successful', [
                'checkout_acceptance_id' => $acceptance->id,
                'user_id' => $user->id,
                'user_name' => $user->getFullNameAttribute(),
                'ip' => request()->ip()
            ]);

            // Registrar validação bem-sucedida no actionlog
            $this->logAction($acceptance, 'eula_validation_success', 'Dados pessoais validados com sucesso');

            $request->session()->put($this->sessionKey($token), [
                'user' => $acceptance->assigned_to_id,
            ]);

            return redirect()->route($acceptance->accepted_at ? 'eula.sign.step1' : 'eula.sign.step2', $token);
            
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Erros de validação do Laravel (CPF inválido, campos obrigatórios, etc)
            Log::warning('Validation exception in validateStep1', [
                'token' => substr($token, 0, 8) . '...',
                'errors' => $e->errors(),
                'ip' => request()->ip()
            ]);
            
            return redirect()->route('eula.sign.step1', $token)
                ->withErrors($e->errors())
                ->withInput();
                
        } catch (\Exception $e) {
            Log::error('Error in validateStep1', [
                'token' => substr($token, 0, 8) . '...',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'ip' => request()->ip()
            ]);

            return redirect()->route('eula.sign.step1', $token)
                ->withErrors(['system' => 'Ocorreu um erro ao processar seus dados. Por favor, tente novamente. Se o problema persistir, entre em contato com o suporte.'])
                ->withInput();
        }
    }

    /**
     * Show Step 2: EULA visualization and acceptance
     */
    public function showStep2($token)
    {
        try {
            Log::info('EULA Step 2 access attempt - DETAILED', [
                'token' => substr($token, 0, 8) . '...',
                'ip' => request()->ip(),
                'user_agent' => request()->userAgent()
            ]);

            $acceptance = $this->validateToken($token);
            
            if (!$acceptance) {
                Log::warning('Invalid token in step 2', [
                    'token' => substr($token, 0, 8) . '...',
                    'ip' => request()->ip()
                ]);

                return view('public.eula.error', [
                    'errorType' => 'invalid_token',
                    'message' => 'Link inválido ou expirado.'
                ]);
            }

            if (!$this->verified($acceptance, $token)) {
                return redirect()->route('eula.sign.step1', $token);
            }

            Log::info('Token validated successfully in step 2', [
                'acceptance_id' => $acceptance->id,
                'user_id' => $acceptance->assignedTo->id
            ]);

            $item = $acceptance->checkoutable;
            
            Log::info('Item retrieved', [
                'item_type' => get_class($item),
                'item_id' => $item->id
            ]);

            // Buscar EULA seguindo a hierarquia correta
            $eula = $this->getEulaText($item);
            session()->put($this->sessionKey($token).'.shown', $this->termsHash($acceptance, $eula));

            Log::info('EULA Step 2 access successful', [
                'checkout_acceptance_id' => $acceptance->id,
                'user_id' => $acceptance->assignedTo->id,
                'item_type' => get_class($item),
                'item_id' => $item->id,
                'eula_length' => strlen($eula),
                'ip' => request()->ip()
            ]);

            // Registrar acesso ao EULA no actionlog
            try {
                $this->logAction($acceptance, 'eula_step2_access', 'Acesso à visualização do termo EULA');
            } catch (\Exception $logError) {
                Log::error('Error logging action', ['error' => $logError->getMessage()]);
            }

            return view('public.eula.step2', [
                'token' => $token,
                'acceptance' => $acceptance,
                'item' => $item,
                'eula' => $eula
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error in showStep2 - DETAILED', [
                'token' => substr($token, 0, 8) . '...',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'ip' => request()->ip()
            ]);

            return response()->json([
                'error' => 'Erro interno do sistema',
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ], 500);
        }
    }

    public function processStep2(Request $request, $token)
    {
        $acceptance = $this->validateToken($token);
        if (!$acceptance || !$this->verified($acceptance, $token)) {
            return redirect()->route('eula.sign.step1', $token);
        }

        $key = $this->sessionKey($token);
        $request->session()->forget($key.'.agreed');
        $request->validate(['action' => 'required|string|in:accept', 'agree' => 'required|accepted']);
        $shown = $request->session()->get($key.'.shown');
        if (!$shown) {
            return redirect()->route('eula.sign.step2', $token);
        }
        $request->session()->put($key.'.agreed', $shown);

        return redirect()->route('eula.sign.step3', $token);
    }

    /**
     * Show Step 3: Digital signature interface
     */
    public function showStep3($token)
    {
        try {
            Log::info('EULA Step 3 access attempt', [
                'token' => substr($token, 0, 8) . '...',
                'ip' => request()->ip(),
                'user_agent' => request()->userAgent()
            ]);

            $acceptance = $this->validateToken($token);
            
            if (!$acceptance) {
                Log::warning('Invalid token in step 3', [
                    'token' => substr($token, 0, 8) . '...',
                    'ip' => request()->ip()
                ]);

                return view('public.eula.error', [
                    'errorType' => 'invalid_token',
                    'message' => 'Link inválido ou expirado.'
                ]);
            }

            if (!$this->verified($acceptance, $token)) {
                return redirect()->route('eula.sign.step1', $token);
            }
            if (!session()->has($this->sessionKey($token).'.agreed')) {
                return redirect()->route('eula.sign.step2', $token);
            }

            Log::info('EULA Step 3 access successful', [
                'checkout_acceptance_id' => $acceptance->id,
                'user_id' => $acceptance->assignedTo->id,
                'user_name' => $acceptance->assignedTo->getFullNameAttribute(),
                'ip' => request()->ip()
            ]);

            return view('public.eula.step3', [
                'token' => $token,
                'acceptance' => $acceptance
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error in showStep3', [
                'token' => substr($token, 0, 8) . '...',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'ip' => request()->ip()
            ]);

            return view('public.eula.error', [
                'errorType' => 'system_error',
                'message' => 'Erro interno do sistema.'
            ]);
        }
    }

    /**
     * Process digital signature and finalize acceptance
     */
    public function processSignature(Request $request, $token)
    {
        $acceptance = $this->validateToken($token);
        if (!$acceptance) {
            return response()->json(['message' => 'Link inválido ou expirado.'], 400);
        }

        $key = $this->sessionKey($token);
        $agreed = $request->session()->get($key.'.agreed');
        abort_unless($this->verified($acceptance, $token) && $agreed, 403);

        $maxBytes = config('eula.max_signature_size', 1048576);
        $request->validate([
            'signature_data' => ['required', 'string', 'regex:/^data:image\/png;base64,/', 'max:'.(24 + 4 * ceil($maxBytes / 3))],
            'signature_metadata' => 'nullable|string|json',
        ]);
        $image = CheckoutAcceptanceFiles::signatureImage($request->signature_data);
        if ($image === null) {
            return response()->json(['message' => 'Assinatura inválida.'], 422);
        }

        $metadata = json_decode($request->signature_metadata ?? '{}', true);
        $filename = 'signature_'.$acceptance->id.'_'.Str::uuid().'.png';
        $signaturePath = 'private_uploads/signatures/'.$filename;
        $files = new CheckoutAcceptanceFiles();
        try {
            $signed = DB::transaction(function () use ($acceptance, $token, $agreed, $image, $metadata, $filename, $signaturePath, $files) {
                $record = $acceptance->lockForResponse();
                abort_unless($record && $record->isPending() && $record->hasCurrentCheckout()
                    && $record->assignedTo && $record->isTokenValid() && hash_equals($record->token, $token)
                    && $this->verified($record, $token), 409, 'Este termo não está mais disponível para assinatura.');

                $text = $this->getEulaText($record->checkoutable);
                abort_unless(hash_equals($agreed, $this->termsHash($record, $text)), 409);

                $record->token = hash('sha256', $token);
                $record->token_expires_at = null;
                $record->signature_ip = request()->ip();
                $record->signature_device_type = data_get($metadata, 'device.deviceType');
                $record->signature_latitude = data_get($metadata, 'geolocation.latitude');
                $record->signature_longitude = data_get($metadata, 'geolocation.longitude');
                $record->accept($filename, $text);

                $pdf = $this->generateAcceptancePdf($record, $image);
                $files->write($signaturePath, $image);
                $files->write($this->receiptPath($record), $pdf);

                return $record;
            });
        } catch (Throwable $error) {
            $files->discard();
            if ($error instanceof HttpExceptionInterface) {
                throw $error;
            }
            report($error);

            return response()->json(['message' => 'Não foi possível armazenar a assinatura. Tente novamente.'], 500);
        }

        $request->session()->forget([$key.'.agreed', $key.'.shown']);
        $this->logAction($signed, 'eula_signature_completed', 'Assinatura digital do termo EULA finalizada com sucesso');

        return response()->json([
            'success' => true,
            'redirect_url' => route('eula.sign.step1', $token),
        ]);
    }

    /**
     * Validate token and return checkout acceptance
     */
    private function validateToken($token)
    {
        if (!$token) {
            Log::warning('Empty token provided', [
                'ip' => request()->ip(),
                'user_agent' => request()->userAgent()
            ]);
            return null;
        }

        // Log do token recebido para debug
        Log::info('Token validation attempt', [
            'token' => substr($token, 0, 8) . '...',
            'token_length' => strlen($token),
            'ip' => request()->ip()
        ]);

        $acceptance = CheckoutAcceptance::pending()->where('token', $token)->first();
        
        if (!$acceptance || !hash_equals($acceptance->token, $token)) {
            Log::warning('Token not found in database', [
                'token' => substr($token, 0, 8) . '...',
                'ip' => request()->ip(),
                'total_tokens_in_db' => CheckoutAcceptance::whereNotNull('token')->count()
            ]);
            return null;
        }

        // Log detalhado do token encontrado
        Log::info('Token found in database', [
            'token' => substr($token, 0, 8) . '...',
            'checkout_acceptance_id' => $acceptance->id,
            'token_expires_at' => $acceptance->token_expires_at,
            'is_blocked' => $acceptance->isBlocked(),
            'is_pending' => $acceptance->isPending(),
            'ip' => request()->ip()
        ]);

        if (!$acceptance->isTokenValid()) {
            Log::warning('Token validation failed', [
                'token' => substr($token, 0, 8) . '...',
                'checkout_acceptance_id' => $acceptance->id,
                'token_expires_at' => $acceptance->token_expires_at,
                'is_blocked' => $acceptance->isBlocked(),
                'is_future' => $acceptance->token_expires_at ? $acceptance->token_expires_at->isFuture() : false,
                'ip' => request()->ip()
            ]);
            return null;
        }

        return $acceptance->hasCurrentCheckout() && $acceptance->assignedTo ? $acceptance : null;
    }

    /**
     * Log action to Snipe-IT actionlog system
     */
    private function logAction($acceptance, $action, $note)
    {
        try {
            $user = $acceptance->assignedTo;
            $checkoutable = $acceptance->checkoutable;

            if (!$user || !$checkoutable) {
                Log::warning('Cannot log action: missing user or checkoutable', [
                    'action' => $action,
                    'checkout_acceptance_id' => $acceptance->id,
                    'has_user' => !is_null($user),
                    'has_checkoutable' => !is_null($checkoutable),
                ]);
                return;
            }

            $actionlog = new Actionlog();
            $actionlog->item_type = CheckoutAcceptance::class;
            $actionlog->item_id = $acceptance->id;
            $actionlog->created_by = $user->id;
            $actionlog->action_type = $action;
            $actionlog->note = $note;
            $actionlog->target_type = get_class($checkoutable);
            $actionlog->target_id = $checkoutable->id;
            $actionlog->created_at = now();
            $actionlog->remote_ip = request()->ip();
            $actionlog->user_agent = request()->userAgent();
            $actionlog->save();

            Log::info('Action logged to actionlog', [
                'actionlog_id' => $actionlog->id,
                'action_type' => $action,
                'checkout_acceptance_id' => $acceptance->id,
                'created_by' => $user->id
            ]);

        } catch (\Throwable $e) {
            Log::error('Failed to log action to actionlog', [
                'error' => $e->getMessage(),
                'action' => $action,
                'checkout_acceptance_id' => $acceptance->id
            ]);
        }
    }

    /**
     * Validate user data (CPF and name) against user record
     */
    private function validateUserData($inputCpf, $inputName, $user)
    {
        $errors = [];
        $valid = true;
        
        // Validate CPF against user's employee number
        if (!$this->validateCpf($inputCpf, $user->employee_num)) {
            $errors['cpf'] = 'CPF não confere com o usuário do termo.';
            $valid = false;
        }
        
        // Validate name (case-insensitive, remove accents)
        $fullUserName = trim($user->first_name . ' ' . $user->last_name);
        if (!$this->validateName($inputName, $fullUserName)) {
            $errors['full_name'] = 'Nome não confere com o usuário do termo.';
            $valid = false;
        }
        
        Log::debug('validateUserData result', [
            'valid' => $valid,
            'errors' => $errors
        ]);

        return [
            'valid' => $valid,
            'errors' => $errors
        ];
    }

    /**
     * Validate CPF against user's employee number
     */
    private function validateCpf($inputCpf, $userEmployeeNum)
    {
        // Remove any formatting from both CPFs
        $inputCpf = preg_replace('/[^0-9]/', '', $inputCpf);
        $userCpf = preg_replace('/[^0-9]/', '', $userEmployeeNum);
        
        // Log para debug
        Log::info('CPF validation attempt', [
            'input_cpf' => substr($inputCpf, 0, 3) . '***' . substr($inputCpf, -2),
            'user_cpf' => $userCpf ? substr($userCpf, 0, 3) . '***' . substr($userCpf, -2) : 'empty',
            'input_length' => strlen($inputCpf),
            'user_length' => strlen($userCpf),
            'match' => $inputCpf === $userCpf
        ]);
        
        // Check if user has employee_num set
        if (empty($userCpf)) {
            Log::warning('User has no employee_num (CPF) set');
            return false;
        }
        
        // Basic validation - check if they match
        return $inputCpf === $userCpf;
    }

    /**
     * Validate name (case-insensitive, remove accents)
     */
    private function validateName($inputName, $userName)
    {
        // Normalize both names
        $inputNameNormalized = $this->normalizeName($inputName);
        $userNameNormalized = $this->normalizeName($userName);
        
        return $inputNameNormalized === $userNameNormalized;
    }

    /**
     * Normalize name for comparison
     */
    private function normalizeName($name)
    {
        // Convert to lowercase (mb_strtolower handles UTF-8 accented chars)
        $name = mb_strtolower(trim($name), 'UTF-8');
        
        // Remove accents using transliterator (works on Alpine/musl and glibc)
        if (class_exists('Transliterator')) {
            $transliterator = \Transliterator::create('Any-Latin; Latin-ASCII');
            if ($transliterator) {
                $name = $transliterator->transliterate($name);
            }
        } elseif (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
            if ($converted !== false) {
                $name = $converted;
            }
        }

        // Fallback: manual accent removal for Portuguese characters
        $name = strtr($name, [
            'á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a',
            'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
            'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i',
            'ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o',
            'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u',
            'ç'=>'c','ñ'=>'n',
        ]);
        
        // Remove any remaining special characters
        $name = preg_replace('/[^a-z0-9\s]/', '', $name);
        
        // Remove extra spaces and normalize to single spaces
        $name = preg_replace('/\s+/', ' ', $name);
        
        // Final trim
        return trim($name);
    }

    private function sessionKey(string $token): string
    {
        return 'eula.'.hash('sha256', $token);
    }

    private function verified(CheckoutAcceptance $acceptance, string $token): bool
    {
        return $acceptance->assigned_to_id !== null
            && session($this->sessionKey($token).'.user') === $acceptance->assigned_to_id;
    }

    private function termsHash(CheckoutAcceptance $acceptance, string $text): string
    {
        return hash('sha256', implode('|', [
            $acceptance->checkoutable_type, $acceptance->checkoutable_id, $text,
        ]));
    }

    // A completed link is a receipt locator only. It cannot validate as a signing token.
    private function signedAcceptance(?string $token): ?CheckoutAcceptance
    {
        if (!$token) {
            return null;
        }

        return CheckoutAcceptance::completed()->whereNull('declined_at')
            ->where('token', hash('sha256', $token))->first();
    }

    public function showSuccess($token = null)
    {
        $acceptance = $this->signedAcceptance($token);
        abort_unless($acceptance, 404);

        return $this->receipt($acceptance, $token);
    }

    private function receipt(CheckoutAcceptance $acceptance, string $token)
    {
        return response()->view('public.eula.success', [
            'token' => $token,
            'acceptance' => $acceptance,
            'verified' => $this->verified($acceptance, $token),
        ])->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function download($token)
    {
        $acceptance = $this->signedAcceptance($token);
        abort_unless($acceptance, 404);
        abort_unless($this->verified($acceptance, $token), 403);
        $path = $this->receiptPath($acceptance);
        abort_unless(Storage::exists($path), 404);

        return Storage::download($path, 'termo-assinado-'.$acceptance->id.'.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function receiptPath(CheckoutAcceptance $acceptance): string
    {
        return 'private_uploads/eula-receipts/'.basename($acceptance->signature_filename, '.png').'.pdf';
    }

    /**
     * Get EULA text based on item type with caching
     * Hierarchy: Model EULA → Category EULA → Default EULA
     */
    private function getEulaText($item)
    {
        $itemType = get_class($item);
        $itemId = $item->id;
        $cacheKey = "eula_text_{$itemType}_{$itemId}";
        
        $cacheDuration = config('eula.eula_cache_duration', 3600);
        return \Illuminate\Support\Facades\Cache::remember($cacheKey, $cacheDuration, function () use ($item) {
            $eula = null;
            $source = 'none';
            
            // Para Assets: verificar Model EULA → Category EULA
            if ($item instanceof Asset) {
                // 1. Primeiro: EULA do Modelo
                if ($item->model && !empty($item->model->eula_text)) {
                    $eula = $item->model->eula_text;
                    $source = 'model';
                }
                // 2. Segundo: EULA da Categoria (se não encontrou no modelo)
                elseif ($item->model && $item->model->category && !empty($item->model->category->eula_text)) {
                    $eula = $item->model->category->eula_text;
                    $source = 'category';
                }
            }
            // Para outros tipos de item
            elseif ($item instanceof License && !empty($item->eula_text)) {
                $eula = $item->eula_text;
                $source = 'license';
            } elseif ($item instanceof Accessory && !empty($item->eula_text)) {
                $eula = $item->eula_text;
                $source = 'accessory';
            } elseif ($item instanceof Component && !empty($item->eula_text)) {
                $eula = $item->eula_text;
                $source = 'component';
            } elseif ($item instanceof Consumable && !empty($item->eula_text)) {
                $eula = $item->eula_text;
                $source = 'consumable';
            }
            
            // 3. Último: EULA Padrão (se não encontrou nenhum)
            if (empty($eula)) {
                $eula = $this->getDefaultEulaText($item);
                $source = 'default';
            }
            
            // Log da fonte do EULA para debug
            Log::info('EULA text retrieved', [
                'item_type' => get_class($item),
                'item_id' => $item->id,
                'item_name' => $item->name ?? 'N/A',
                'eula_source' => $source,
                'eula_length' => strlen($eula),
                'model_id' => $item instanceof Asset && $item->model ? $item->model->id : null,
                'category_id' => $item instanceof Asset && $item->model && $item->model->category ? $item->model->category->id : null
            ]);
            
            return $eula;
        });
    }

    /**
     * Mask CPF for user hint
     */
    private function maskCpf($cpf)
    {
        if (empty($cpf)) {
            return 'CPF não cadastrado';
        }
        $cpf = preg_replace('/[^0-9]/', '', $cpf);
        if (strlen($cpf) !== 11) {
            return 'CPF incompleto no cadastro';
        }
        // Ex: 09*.***.***-39
        return substr($cpf, 0, 2) . '*.***.***-' . substr($cpf, -2);
    }

    /**
     * Mask Name for user hint
     */
    private function maskName($name)
    {
        if (empty($name)) {
            return 'Nome não cadastrado';
        }
        $parts = explode(' ', trim($name));
        $maskedParts = [];
        
        foreach ($parts as $index => $part) {
            if ($index === 0) {
                // First name: reveal first 3 chars
                $revealStart = min(3, strlen($part));
                $maskedParts[] = substr($part, 0, $revealStart) . str_repeat('*', max(0, strlen($part) - $revealStart));
            } elseif ($index === count($parts) - 1) {
                // Last name: reveal last 3 chars
                $revealEnd = min(3, strlen($part));
                $maskedParts[] = str_repeat('*', max(0, strlen($part) - $revealEnd)) . substr($part, -$revealEnd);
            } else {
                // Middle names: all masked
                $maskedParts[] = str_repeat('*', strlen($part));
            }
        }
        
        return implode(' ', $maskedParts);
    }

    /**
     * Get default EULA text when no specific EULA is found
     */
    private function getDefaultEulaText($item)
    {
        $itemName = $item->name ?? 'Item';
        $itemType = 'item';
        
        if ($item instanceof \App\Models\Asset) {
            $itemType = 'ativo';
        } elseif ($item instanceof \App\Models\License) {
            $itemType = 'licença';
        } elseif ($item instanceof \App\Models\Accessory) {
            $itemType = 'acessório';
        } elseif ($item instanceof \App\Models\Component) {
            $itemType = 'componente';
        } elseif ($item instanceof \App\Models\Consumable) {
            $itemType = 'consumível';
        }

        return "TERMO DE ACEITE E RESPONSABILIDADE

Eu, ao assinar este documento, declaro que:

1. RECEBIMENTO: Recebi o {$itemType} \"{$itemName}\" em perfeitas condições de funcionamento.

2. RESPONSABILIDADE: Assumo total responsabilidade pela guarda, conservação e uso adequado do {$itemType} recebido.

3. OBRIGAÇÕES:
   - Utilizar o {$itemType} exclusivamente para fins profissionais
   - Manter o {$itemType} em local seguro e adequado
   - Comunicar imediatamente qualquer problema, dano ou perda
   - Não realizar modificações sem autorização prévia
   - Seguir todas as políticas de segurança da informação da empresa

4. DEVOLUÇÃO: Comprometo-me a devolver o {$itemType} quando solicitado, nas mesmas condições em que foi recebido, considerando o desgaste natural pelo uso.

5. RESPONSABILIZAÇÃO: Em caso de dano, perda ou uso inadequado, assumo a responsabilidade pelos custos de reparo ou substituição.

6. CONFORMIDADE: Declaro estar ciente das políticas internas da empresa e comprometo-me a cumpri-las integralmente.

Data: " . now()->format('d/m/Y') . "

Ao assinar digitalmente este documento, confirmo que li, compreendi e concordo com todos os termos acima descritos.";
    }

    private function generateAcceptancePdf(CheckoutAcceptance $signature, string $image): string
    {
        // Freeze the same text and item data at signature time. Never fetch remote images.
        $parser = new \Parsedown();
        $parser->setSafeMode(true);
        $eulaText = preg_replace('/<img\b[^>]*>/i', '', $parser->text($signature->stored_eula));
        $html = view('reports.pdf.eula-signature', compact('signature', 'eulaText'))->render();

        $pdf = new \TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->SetTitle('Termo assinado #'.$signature->id);
        $pdf->SetMargins(15, 15, 15);
        $pdf->SetAutoPageBreak(true, 20);
        $pdf->AddPage();
        $pdf->writeHTML($html);
        if ($pdf->GetY() > 220) {
            $pdf->AddPage();
        }
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell(0, 8, 'Assinatura do responsável', 0, 1);
        [$width, $height] = getimagesizefromstring($image);
        $scale = min(110 / $width, 42 / $height);
        $pdf->Image('@'.$image, 15, $pdf->GetY(), $width * $scale, $height * $scale, 'PNG');

        return $pdf->Output('', 'S');
    }
}
