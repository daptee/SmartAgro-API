<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Mail\InvitationUserCompanyMailable;
use App\Mail\RecoverPasswordMailable;
use App\Mail\WelcomeUserCompanyMailable;
use App\Mail\WelcomeUserMailable;
use App\Models\Audith;
use App\Models\BranchOffice;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\Country;
use App\Models\UserPlan;
use App\Models\UsersCompany;
use Illuminate\Support\Facades\Auth;
use App\Models\User;
use App\Models\UserType;
use Exception;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use stdClass;

class AuthController extends Controller
{
    public $model = User::class;
    public $s = "usuario";
    public $sp = "usuarios";
    public $ss = "usuario/s";
    public $v = "o";
    public $pr = "el";
    public $prp = "los";

    // public function __construct()
    // {
    //     # By default we are using here auth:api middleware
    //     $this->middleware('auth:api', ['except' => ['auth_login']]);
    // }

    public function auth_register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'id_invitation' => 'nullable|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|string|min:8',
            'id_user_profile' => 'required|numeric',
            'g-recaptcha-response' => 'required',
            'referral_code' => 'nullable|string|max:20',
        ]);

        $action = "Registro de usuario";
        $status = 422;

        if ($validator->fails()) {
            $response = [
                'message' => 'Alguna de las validaciones falló',
                'errors' => $validator->errors(),
            ];
            Audith::new(null, $action, $request->all(), $status, $response);
            return response()->json($response, $status);
        }

        $message = "Error al crear {$this->s} en registro";
        $data = $request->all();
        // aveces no viene el id_invitation
        $id_invitation = $data['id_invitation'] ?? null;
        // $new_user = null;
        $referredBy = null;
        if ($request->filled('referral_code')) {
            $userReferred = User::where('referral_code', $request->referral_code)->first()?->id;

            if ($userReferred) {
                $referredBy = $userReferred;
            };
        }
        //ponemos en null referral_code
        $request->merge(['referral_code' => null]);

        // Configura los parámetros para enviar en la URL
        $params = [
            'secret' => config('services.recaptcha_secret_key'),
            'response' => $request->input('g-recaptcha-response')
        ];

        // Construye la URL con los parámetros
        $url = 'https://www.google.com/recaptcha/api/siteverify?' . http_build_query($params);

        // Realiza la solicitud GET
        $response = file_get_contents($url);

        // Decodifica la respuesta JSON
        $responseData = json_decode($response, true);

        // Verifica si la puntuación es mayor o igual a 0.5
        if (isset($responseData['score']) && $responseData['score'] >= 0.5) {
            try {
                DB::beginTransaction();

                // validamos si existe una invitación
                if ($id_invitation) {
                    $valid_invitation = $this->valid_invitation($id_invitation, $request->input('email'));

                    if (!$valid_invitation) {
                        $response = [
                            'message' => 'Debes registrarte con el correo que recibiste la invitación.',
                            'error_code' => 404
                        ];
                        Audith::new(null, $action, $request->all(), 422, $response);
                        return response()->json($response, 422);
                    }
                } else {
                    $valid_invitation = null;
                }

                $data['referral_code'] = null;
                $data['referred_by'] = $referredBy;

                $new_user = new $this->model($data);
                $new_user->save();

                $data = $this->model::getAllDataUser($new_user->id);
                $message = "Registro de {$this->s} exitoso";

                Audith::new($new_user->id, $action, $request->all(), 200, compact("message", "data"));
                DB::commit();
            } catch (Exception $e) {
                DB::rollBack();
                Audith::new(null, $action, $request->all(), 500, $e->getMessage());
                Log::debug(["message" => $message, "error" => $e->getMessage(), "line" => $e->getLine()]);
                return response(["message" => $message, "error" => $e->getMessage(), "line" => $e->getLine()], 500);
            }

            if ($new_user) {
                try {
                    if ($id_invitation) {
                        $data_invitation = $this->accept_invitation($id_invitation, $request);

                        Log::info($data_invitation);

                        $company = $data_invitation['user_company']['plan']['company'] ?? null;

                        if ($company) {
                            $new_user->update(['id_plan' => 3]);

                            $data['company'] = $company;

                            UserPlan::save_history($new_user->id, 3, ['reason' => 'Aceptó la invitación al plan de empresa', 'company' => $company], null, null);
                            Mail::to($new_user->email)->send(new WelcomeUserMailable($new_user));
                            Audith::new($new_user->id, "Envio de mail de bienvenida de empresa exitoso.", $request->all(), 200, null);
                        } else {
                            Audith::new($new_user->id, "Error al enviar mail de bienvenida de empresa.", $request->all(), 500, $company);
                        }
                    } else {
                        Mail::to($new_user->email)->send(new WelcomeUserMailable($new_user));
                        Audith::new($new_user->id, "Envio de mail de bienvenida exitoso.", $request->all(), 200, null);
                    }
                } catch (Exception $e) {
                    Audith::new($new_user->id, "Error al enviar mail de bienvenida.", $request->all(), 500, $e->getMessage());
                    Log::debug(["message" => "Error al enviar mail de bienvenida.", "error" => $e->getMessage(), "line" => $e->getLine()]);
                    // Retornamos que no se pudo enviar el mail o no hace falta solo queda en el log?
                }
            }
        } else {
            $response = ['message' => 'Error en validacion de recaptcha.'];
            Audith::new(null, $action, $request->all(), $status, $response);
            return response()->json($response, $status);
        }

        return response(compact("message", "data"));
    }

    public function resend_welcome_email(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email',
        ]);

        $action = "Reenvio de mail de bienvenida.";
        $status = 422;

        if ($validator->fails()) {
            $response = [
                'message' => 'Alguna de las validaciones falló',
                'errors' => $validator->errors(),
            ];
            Audith::new(null, $action, $request->all(), $status, $response);
            return response()->json($response, $status);
        }

        $email = $request->email;
        $message = "Reenvio de mail de bienvenida exitoso.";
        try {
            $user = User::where('email', $email)->first();
            if (!$user) {
                $response = ['message' => 'Usuario no valido.'];
                Audith::new(null, $action, $request->all(), 400, $response);
                return response()->json($response, 400);
            }
            Mail::to($user->email)->send(new WelcomeUserMailable($user));
            Audith::new($user->id, $action, $request->all(), 200, ["message" => $message]);
        } catch (Exception $e) {
            $message = 'Error en reenvio de mail de bienvenida.';
            $response = [
                'message' => $message,
                'error' => $e->getMessage(),
                "line" => $e->getLine()
            ];
            Audith::new($user->id, $message, $request->all(), 500, $response);
            Log::debug($response);
            return response()->json($response, 500);
        }

        return response()->json(['message' => $message], 200);
    }

    public function auth_account_confirmation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required',
            // 'password' => 'required',
        ]);

        $action = "Confirmación de cuenta";
        $status = 422;

        if ($validator->fails()) {
            $response = [
                'message' => 'Alguna de las validaciones falló',
                'errors' => $validator->errors(),
            ];
            Audith::new(null, $action, $request->all(), $status, $response);
            return response()->json($response, $status);
        }

        $message = "Confirmación de cuenta exitosa.";

        try {
            $decrypted_email = Crypt::decrypt($request->email);
            // dd($decrypted_email);
            $user = User::where('email', $decrypted_email)->first();

            if (!$user) {
                $response = ['message' => 'Datos incompletos para procesar la confirmación de la cuenta.'];
                Audith::new(null, $action, $request->all(), 400, $response);
                return response()->json($response, 400);
            }

            DB::beginTransaction();

            // $user->password = $request->password;
            $user->email_confirmation = now()->format('Y-m-d H:i:s');
            $user->save();

            Audith::new($user->id, $action, $request->email, 200, ['message' => $message]);
            DB::commit();
        } catch (DecryptException $e) {
            DB::rollBack();
            $response = ["message" => "Error al realizar confirmación de cuenta.", "error" => $e->getMessage(), "line" => $e->getLine()];
            Audith::new(null, $action, $request->email, 500, $response);
            Log::debug($response);
            return response($response, 500);
        }

        return response()->json(['message' => $message], 200);
    }

    public function auth_login(LoginRequest $request)
    {
        $credentials = $request->only('email', 'password');
        $action = "Login de usuario";
        $company = null;
        try {
            $user = User::where('email', $credentials['email'])->first();

            if (!$user) {
                $response = ['message' => 'Usuario y/o clave no válidos.'];
                Audith::new(null, $action, $credentials, 400, $response);
                return response()->json($response, 400);
            }

            // Verificar si el usuario tiene el email confirmado
            if (is_null($user->email_confirmation)) {
                $response = ['message' => 'La cuenta no está verificada. Por favor, verifica tu correo electrónico.'];
                Audith::new($user->id, $action, $credentials, 400, $response);
                return response()->json($response, 400);
            }

            if ($user->id_status == 2) {
                $response = ['message' => 'Usuario y/o clave no válidos.'];
                Audith::new($user->id, $action, $credentials, 400, $response);
                return response()->json($response, 400);
            }

            if (!$token = auth()->attempt($credentials)) {
                $response = ['message' => 'Usuario y/o clave no válidos.'];
                Audith::new(null, $action, $credentials, 401, $response);
                return response()->json($response, 401);
            }

            if ($user->id_plan == 3) {
                $company = UsersCompany::where('id_user', $user->id)
                    ->with('plan.company')
                    ->first();
            }

            Audith::new($user->id, $action, $credentials, 200, $this->respondWithToken($token, $company));
        } catch (Exception $e) {
            $response = ["message" => "No fue posible crear el Token de Autenticación.", "error" => $e->getMessage(), "line" => $e->getLine()];
            Audith::new(null, $action, $credentials, 500, $response);
            Log::debug($response);
            return response()->json($response, 500);
        }

        Log::info($company);

        return $this->respondWithToken($token, $company);
    }

    public function auth_login_google(Request $request)
    {
        $action = "Login de usuario con Google";

        $validator = Validator::make($request->all(), [
            'id_token' => 'required|string',
        ]);

        if ($validator->fails()) {
            $response = [
                'message' => 'Alguna de las validaciones falló',
                'errors' => $validator->errors(),
            ];
            Audith::new(null, $action, null, 422, $response);
            return response()->json($response, 422);
        }

        try {
            $google_user = $this->verify_google_id_token($request->input('id_token'));

            if (!$google_user) {
                $response = ['message' => 'Token de Google no válido.'];
                Audith::new(null, $action, null, 401, $response);
                return response()->json($response, 401);
            }

            $email = $google_user['email'];
            $user = User::where('email', $email)->first();

            if (!$user) {
                $response = ['message' => 'No existe una cuenta registrada con este correo. Por favor, regístrate primero.'];
                Audith::new(null, $action, ['email' => $email], 404, $response);
                return response()->json($response, 404);
            }

            return $this->login_google_user($user, $action, $google_user['picture'] ?? null);
        } catch (Exception $e) {
            $response = ["message" => "No fue posible crear el Token de Autenticación.", "error" => $e->getMessage(), "line" => $e->getLine()];
            Audith::new(null, $action, null, 500, $response);
            Log::debug($response);
            return response()->json($response, 500);
        }
    }

    public function auth_register_google(Request $request)
    {
        $action = "Registro de usuario con Google";

        $validator = Validator::make($request->all(), [
            'id_token' => 'required|string',
            'id_user_profile' => 'required|numeric',
            'id_invitation' => 'nullable|string|max:255',
            'referral_code' => 'nullable|string|max:20',
        ]);

        if ($validator->fails()) {
            $response = [
                'message' => 'Alguna de las validaciones falló',
                'errors' => $validator->errors(),
            ];
            Audith::new(null, $action, $request->except('id_token'), 422, $response);
            return response()->json($response, 422);
        }

        $audit_data = $request->except('id_token');

        try {
            $google_user = $this->verify_google_id_token($request->input('id_token'));
        } catch (Exception $e) {
            $response = ["message" => "Error al validar el token de Google.", "error" => $e->getMessage(), "line" => $e->getLine()];
            Audith::new(null, $action, $audit_data, 500, $response);
            Log::debug($response);
            return response()->json($response, 500);
        }

        if (!$google_user) {
            $response = ['message' => 'Token de Google no válido.'];
            Audith::new(null, $action, $audit_data, 401, $response);
            return response()->json($response, 401);
        }

        $email = $google_user['email'];
        $audit_data['email'] = $email;

        // Si ya tiene cuenta, no la duplicamos: lo logueamos directamente
        $existing_user = User::where('email', $email)->first();
        if ($existing_user) {
            return $this->login_google_user($existing_user, $action, $google_user['picture'] ?? null);
        }

        $id_invitation = $request->input('id_invitation');

        $referred_by = null;
        if ($request->filled('referral_code')) {
            $referred_by = User::where('referral_code', $request->referral_code)->first()?->id;
        }

        try {
            DB::beginTransaction();

            if ($id_invitation && !$this->valid_invitation($id_invitation, $email)) {
                DB::rollBack();
                $response = [
                    'message' => 'Debes registrarte con el correo que recibiste la invitación.',
                    'error_code' => 404
                ];
                Audith::new(null, $action, $audit_data, 422, $response);
                return response()->json($response, 422);
            }

            $new_user = new $this->model([
                'name' => $google_user['given_name'] ?? Str::before($google_user['name'] ?? $email, ' '),
                'last_name' => $google_user['family_name'] ?? '',
                'email' => $email,
                // Contraseña aleatoria: si luego quiere entrar con email/clave usa "recuperar contraseña"
                'password' => Str::random(32),
                'id_user_profile' => $request->input('id_user_profile'),
                'referral_code' => null,
                'referred_by' => $referred_by,
                // Google ya verificó el correo
                'email_confirmation' => now()->format('Y-m-d H:i:s'),
            ]);
            $new_user->save();

            Audith::new($new_user->id, $action, $audit_data, 200, ['message' => "Registro de {$this->s} exitoso"]);
            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            $response = ["message" => "Error al crear {$this->s} en registro", "error" => $e->getMessage(), "line" => $e->getLine()];
            Audith::new(null, $action, $audit_data, 500, $response);
            Log::debug($response);
            return response()->json($response, 500);
        }

        if ($id_invitation) {
            try {
                $data_invitation = $this->accept_invitation($id_invitation, $request);
                $company = $data_invitation['user_company']['plan']['company'] ?? null;

                if ($company) {
                    $new_user->update(['id_plan' => 3]);
                    UserPlan::save_history($new_user->id, 3, ['reason' => 'Aceptó la invitación al plan de empresa', 'company' => $company], null, null);
                } else {
                    Audith::new($new_user->id, "Error al aceptar invitación de empresa en registro con Google.", $audit_data, 500, $company);
                }
            } catch (Exception $e) {
                Audith::new($new_user->id, "Error al aceptar invitación de empresa en registro con Google.", $audit_data, 500, $e->getMessage());
                Log::debug(["message" => "Error al aceptar invitación en registro con Google.", "error" => $e->getMessage(), "line" => $e->getLine()]);
            }
        }

        try {
            return $this->login_google_user($new_user->fresh(), $action, $google_user['picture'] ?? null);
        } catch (Exception $e) {
            $response = ["message" => "Usuario registrado, pero no fue posible crear el Token de Autenticación.", "error" => $e->getMessage(), "line" => $e->getLine()];
            Audith::new($new_user->id, $action, $audit_data, 500, $response);
            Log::debug($response);
            return response()->json($response, 500);
        }
    }

    /**
     * Genera el JWT para un usuario ya validado por Google (login o registro).
     */
    protected function login_google_user(User $user, string $action, ?string $picture_url = null)
    {
        $company = null;

        if ($user->id_status == 2) {
            $response = ['message' => 'Usuario y/o clave no válidos.'];
            Audith::new($user->id, $action, ['email' => $user->email], 400, $response);
            return response()->json($response, 400);
        }

        // Google ya verificó el correo: si la cuenta no estaba confirmada, la confirmamos
        if (is_null($user->email_confirmation)) {
            $user->email_confirmation = now()->format('Y-m-d H:i:s');
            $user->save();
        }

        // Foto de perfil de Google, solo si todavía no tiene una (no pisamos la que subió).
        // Va antes de generar el token porque el JWT incluye profile_picture.
        if (empty($user->profile_picture) && $picture_url) {
            $path = $this->save_google_profile_picture($picture_url);
            if ($path) {
                $user->profile_picture = $path;
                $user->save();
            }
        }

        $token = auth()->login($user);

        if ($user->id_plan == 3) {
            $company = UsersCompany::where('id_user', $user->id)
                ->with('plan.company')
                ->first();
        }

        $response = $this->respondWithToken($token, $company);
        Audith::new($user->id, $action, ['email' => $user->email], 200, $response);

        return $response;
    }

    /**
     * Descarga la foto de perfil de Google y la guarda en public/users/profiles/
     * (mismo formato que la subida manual). Devuelve la ruta relativa o null si falla;
     * un error acá nunca debe impedir el login.
     */
    protected function save_google_profile_picture(string $picture_url): ?string
    {
        try {
            $host = parse_url($picture_url, PHP_URL_HOST) ?? '';
            if (parse_url($picture_url, PHP_URL_SCHEME) !== 'https' || !str_ends_with($host, '.googleusercontent.com')) {
                return null;
            }

            // Google entrega la foto a 96px (sufijo "=s96-c"); pedimos una versión más grande
            $picture_url = preg_replace('/=s\d+(-c)?$/', '=s400-c', $picture_url);

            $response = Http::timeout(10)->get($picture_url);
            if (!$response->successful()) {
                return null;
            }

            $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
            $content_type = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
            $body = $response->body();

            if (!isset($extensions[$content_type]) || strlen($body) === 0 || strlen($body) > 2 * 1024 * 1024) {
                return null;
            }

            $folder = 'users/profiles/';
            if (!is_dir(public_path($folder))) {
                mkdir(public_path($folder), 0755, true);
            }

            $file_name = Str::random(5) . time() . '.' . $extensions[$content_type];
            file_put_contents(public_path($folder . $file_name), $body);

            return '/' . $folder . $file_name;
        } catch (Exception $e) {
            Log::debug(["message" => "Error al guardar foto de perfil de Google", "error" => $e->getMessage(), "line" => $e->getLine()]);
            return null;
        }
    }

    /**
     * Valida un ID token de Google (Google Identity Services) y devuelve sus datos,
     * o null si no es válido, no es para nuestro client id o el email no está verificado.
     */
    protected function verify_google_id_token(string $id_token): ?array
    {
        $client_id = config('services.google.client_id');

        if (!$client_id) {
            throw new Exception('GOOGLE_CLIENT_ID no está configurado.');
        }

        $response = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', [
            'id_token' => $id_token,
        ]);

        if (!$response->successful()) {
            return null;
        }

        $payload = $response->json();

        $valid_issuer = in_array($payload['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true);
        $valid_audience = ($payload['aud'] ?? null) === $client_id;
        $email_verified = in_array($payload['email_verified'] ?? null, [true, 'true'], true);
        $not_expired = isset($payload['exp']) && (int) $payload['exp'] > time();

        if (!$valid_issuer || !$valid_audience || !$email_verified || !$not_expired || empty($payload['email'])) {
            return null;
        }

        return $payload;
    }

    public function auth_login_admin(LoginRequest $request)
    {
        $credentials = $request->only('email', 'password');
        $action = "Login administrador empresa";

        try {
            $user = User::where('email', $credentials['email'])->first();

            if (!$user) {
                $response = ['message' => 'Usuario y/o clave no válidos.'];
                Audith::new(null, $action, $credentials, 400, $response);
                return response()->json($response, 400);
            }

            if (is_null($user->email_confirmation)) {
                $response = ['message' => 'La cuenta no está verificada. Por favor, verifica tu correo electrónico.'];
                Audith::new($user->id, $action, $credentials, 400, $response);
                return response()->json($response, 400);
            }

            if ($user->id_status == 2) {
                $response = ['message' => 'Usuario y/o clave no válidos.'];
                Audith::new($user->id, $action, $credentials, 400, $response);
                return response()->json($response, 400);
            }

            // Intentar autenticación
            if (!$token = auth()->attempt($credentials)) {
                $response = ['message' => 'Usuario y/o clave no válidos.'];
                Audith::new(null, $action, $credentials, 401, $response);
                return response()->json($response, 401);
            }

            // Verificar si el usuario tiene acceso al panel de administración
            $hasAdminAccess = $user->roles()->where('admin_access', 1)->exists();

            if (!$hasAdminAccess) {
                $response = ['message' => 'Usuario no autorizado para acceder.'];
                Audith::new($user->id, $action, $credentials, 403, $response);
                return response()->json($response, 403);
            }

            $company = null;

            if ($user->id_plan == 3) {
                $company = UsersCompany::where('id_user', $user->id)
                    ->with('plan.company')
                    ->first();
            }

            $roles = $user->roles()->where('admin_access', 1)->with('modules')->get()->each->makeHidden('pivot');

            $data = [
                'access_token' => $token,
                'user' => [
                    'id'              => $user->id,
                    'name'            => $user->name,
                    'last_name'       => $user->last_name,
                    'email'           => $user->email,
                    'roles'           => $roles,
                    'allowed_modules' => $user->getJWTCustomClaims()['allowed_modules'] ?? [],
                ],
            ];

            if ($company) {
                $data['company_plan'] = $company;
            }

            $response = ['message' => 'Login exitoso.', 'data' => $data];
            Audith::new($user->id, $action, $credentials, 200, $response);
            return response()->json($response, 200);

        } catch (Exception $e) {
            $response = ["message" => "Error al intentar autenticar al administrador.", "error" => $e->getMessage(), "line" => $e->getLine()];
            Audith::new(null, $action, $credentials, 500, $response);
            Log::debug($response);
            return response()->json($response, 500);
        }
    }


    public function auth_password_recovery(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required',
            // 'password' => 'required',
        ]);

        $action = "Cambio de contraseña";
        $message = "Contraseña actualizada con exito.";
        $status = 422;

        if ($validator->fails()) {
            $response = [
                'message' => 'Alguna de las validaciones falló',
                'errors' => $validator->errors(),
            ];
            Audith::new(null, $action, $request->all(), $status, $response);
            return response()->json($response, $status);
        }

        try {
            // $decrypted_email = Crypt::decrypt($request->email);

            $user = User::where('email', $request->email)->first();

            if (!$user) {
                $response = ['message' => 'Datos incompletos para procesar el cambio de contraseña.'];
                Audith::new(null, $action, $request->all(), 400, $response);
                return response()->json($response, 400);
            }

            DB::beginTransaction();

            $str_random_password = Str::random(10);
            $user->password = $str_random_password;
            $user->save();

            Audith::new($user->id, $action, $request->email, 200, ['message' => $message]);

            try {
                Mail::to($user->email)->send(new RecoverPasswordMailable($user, $str_random_password));
                Audith::new($user->id, $action, $request->email, 200, null);
            } catch (Exception $e) {
                $response = ["message" => "Error en recupero de contraseña", "error" => $e->getMessage(), "line" => $e->getLine()];
                Audith::new($user->id, $action, $request->email, 500, $response);
                Log::debug($response);
                return response($response, 500);
            }
            DB::commit();
        } catch (DecryptException $e) {
            DB::rollBack();
            $response = ["message" => "Error al actualizar contraseña", "error" => $e->getMessage(), "line" => $e->getLine()];
            Audith::new(null, $action, $request->email, 500, $response);
            Log::debug($response);
            return response($response, 500);
        }

        return response()->json(['message' => $message], 200);
    }

    public function auth_password_recovery_token(Request $request)
    {
        $validator = Validator::make($request->all(), [
            // 'old_password' => 'required',
            'password' => 'required',
        ]);

        $action = "Cambio de contraseña";
        $status = 422;

        if ($validator->fails()) {
            $response = [
                'message' => 'Alguna de las validaciones falló',
                'errors' => $validator->errors(),
            ];
            Audith::new(null, $action, $request->all(), $status, $response);
            return response()->json($response, $status);
        }

        $message = "Error al actualizar contraseña";
        $id_user = Auth::user()->id ?? null;

        try {

            $user = User::find(Auth::user()->id);

            // if(!Hash::check($request->old_password, $user->password))
            // return response()->json(['message' => 'Contraseña anterior incorrecta.'], 400);

            DB::beginTransaction();

            $user->password = $request->password;
            $user->save();

            $message = "Contraseña actualizada con exito.";
            Audith::new($id_user, $action, $request->all(), 200, ['message' => $message]);
            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            $response = ["message" => $message, "error" => $e->getMessage(), "line" => $e->getLine()];
            Audith::new($id_user, $action, $request->all(), 500, $response);
            Log::debug($response);
            return response($response, 500);
        }

        return response()->json(['message' => $message], 200);
    }

    public function logout()
    {
        $email = Auth::user()->email;
        $user_id = Auth::user()->id;
        try {
            auth()->logout();

            Audith::new($user_id, "Logout", $email, 200, ['message' => 'Logout exitoso.']);
            return response()->json(['message' => 'Logout exitoso.']);
        } catch (Exception $e) {
            $response = ["message" => "Error al realizar logout", "error" => $e->getMessage(), "line" => $e->getLine()];
            Audith::new($user_id, "Logout", $email, 500, $response);
            Log::debug($response);
            return response($response, 500);
        }
    }



    public function accept_invitation($invitation_token, $request)
    {
        $message = "Error al aceptar la invitación";
        $action = "Aceptar invitación de empresa";
        $data = null;
        $id_user = Auth::user()->id ?? null; // Quien está aceptando

        try {

            $id_invitation = Crypt::decrypt($invitation_token);

            $invitation = CompanyInvitation::find($id_invitation);

            if (!$invitation) {
                $response = [
                    'message' => 'No se encontró una invitación para este correo.',
                    'error_code' => 404
                ];
                Audith::new($id_user, $action, $request->all(), 422, $response);
                return response()->json($response, 422);
            }

            Log::info('invitacionnnn: ', ['invitacion' => $invitation->id]);
            Log::info($invitation->mail);

            // Buscar usuario por email
            $user = User::where('email', $invitation->mail)->first();

            if (!$user) {
                $response = [
                    'message' => 'No se encontró un usuario registrado con este correo.',
                    'error_code' => 404
                ];
                Audith::new($id_user, $action, $request->all(), 422, $response);
                return response()->json($response, 422);
            }

            // Verificar si ya existe la relación user-company
            $alreadyExists = UsersCompany::where('id_user', $user->id)
                ->where('id_company_plan', $invitation->id_company_plan)
                ->exists();

            if ($alreadyExists) {
                $response = [
                    'message' => 'Este usuario ya pertenece a la empresa.',
                    'error_code' => 404
                ];
                Audith::new($id_user, $action, $request->all(), 422, $response);
                return response()->json($response, 422);
            }

            $invitation->update([
                'status_id' => 2,
            ]);

            // Crear relación users_companies
            $userCompany = UsersCompany::create([
                'id_user' => $user->id,
                'id_company_plan' => $invitation->id_company_plan,
                'id_user_company_rol' => $invitation->id_user_company_rol,
            ]);

            $userCompany->load('user', 'rol', 'plan.company.locality', 'plan.company.status', 'plan.company.category');

            $data = [
                'message' => 'Invitación aceptada exitosamente',
                'user_company' => $userCompany
            ];

            Audith::new($id_user, $action, $request->all(), 201, compact('data'));
        } catch (Exception $e) {
            Audith::new($id_user, $action, $request->all(), 500, $e->getMessage());
            return response(["message" => $message, "error" => $e->getMessage()], 500);
        }

        return $data;
    }

    public function valid_invitation($invitation_token, $user_email)
    {

        $id_invitation = Crypt::decrypt($invitation_token);
        $invitation = CompanyInvitation::find($id_invitation);

        if ($invitation->mail == $user_email) {
            return $invitation;
        } else {
            return null;
        }
    }

    public function check_invitation($invitation_token)
    {
        $action = "Validación de invitación";
        $status = 422;
        $data = null;

        try {
            $id_invitation = Crypt::decrypt($invitation_token);
            $invitation = CompanyInvitation::find($id_invitation);

            if (!$invitation) {
                $response = ['message' => 'No se encontró una invitación para este correo.'];
                Audith::new(null, $action, null, 422, $response);
                return response()->json($response, 422);
            }
            $data = [
                'message' => 'Invitación válida.',
                'data' => $invitation
            ];

            Audith::new(null, $action, null, 200, $data);
        } catch (DecryptException $e) {
            $response = ['message' => 'Error al validar la invitación.'];
            Audith::new(null, $action, null, 500, $response);
            return response()->json($response, 500);
        }

        return response()->json($data, 200);
    }

    protected function respondWithToken($token, $company)
    {
        // $user = JWTAuth::user();

        // $user_response = new stdClass();
        // $user_response->name = $user->name;
        // $user_response->last_name = $user->last_name;
        // $user_response->user_type = $user->user_type;

        if ($company) {
            $data = [
                'access_token' => $token,
                'company_plan' => $company
            ];
        } else {
            $data = [
                'access_token' => $token
            ];
        }

        return response()->json([
            'message' => 'Login exitoso.',
            'data' => $data
        ]);
    }
}
