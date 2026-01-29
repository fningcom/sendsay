<?php
declare(strict_types=1);

define('SENDSAY_ACCOUNT', 'x_1769608066149579');
define('SENDSAY_API_KEY', '19mH7IxS0cLb-QVIHT5RQtKhtx-kRpUOklUxKy3OgDcCP1Nj4lLeN49HZOq-w_5ifghwB4-phrmReFkUO');
define('SENDSAY_API_URL', 'https://api.sendsay.ru/general/api/v100/json/');

define('EMAIL_FROM_NAME', 'Служба поддержки');
define('EMAIL_FROM_ADDRESS', 'fningcom@gmail.com');
define('EMAIL_SUBJECT', 'Подтверждение регистрации питомца');

class SendsayClient
{
    private string $account;
    private string $apiKey;

    public function __construct(string $account, string $apiKey)
    {
        $this->account = $account;
        $this->apiKey = $apiKey;
    }

    private function request(array $data): array
    {
        $data['apikey'] = $this->apiKey;

        $ch = curl_init(SENDSAY_API_URL . $this->account);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 30,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            throw new RuntimeException('cURL error: ' . curl_error($ch));
        }

        curl_close($ch);

        if ($httpCode !== 200) {
            throw new RuntimeException("API HTTP error: {$httpCode}");
        }

        $result = json_decode($response, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('Invalid JSON response: ' . json_last_error_msg());
        }

        if (!empty($result['errors'])) {
            throw new RuntimeException('Sendsay error: ' . json_encode($result['errors'][0], JSON_UNESCAPED_UNICODE));
        }

        return $result;
    }

    // Добавление или обновление подписчика

    public function createOrUpdateMember(string $email, string $name, string $petName, string $petCategory, string $confirmToken): array
    {
        return $this->request([
            'action' => 'member.set',
            'email' => $email,
            'addr_type' => 'email',
            'if_exists' => 'overwrite',
            'newbie.confirm' => 0,
            'list' => 'pl27907',
            'obj' => [
                'custom' => [
                    'q1' => $petCategory,
                    'q2' => $petName,
                    'q3' => $confirmToken
                ]
            ],
        ]);
    }

    // Отправка триггерного письма
    public function sendTriggerEmail(string $email, string $confirmUrl): array
    {
        return $this->request([
            'action' => 'issue.send',
            'sendwhen' => 'now',
            'letter' => [
                'subject' => EMAIL_SUBJECT,
                'from.name' => EMAIL_FROM_NAME,
                'from.email' => EMAIL_FROM_ADDRESS,
                'message' => [
                    'html' => $this->buildEmailTemplate($confirmUrl),
                ],
            ],
            'users.list' => [$email],
            'group' => 'personal',
        ]);
    }

    private function buildEmailTemplate(string $confirmUrl): string
    {
        return <<<HTML
<!DOCTYPE html>
<html lang="ru">
<head><meta charset="UTF-8"><title>Подтверждение</title></head>
<body>
    <p>Спасибо за регистрацию! Подтвердите email:</p>
    <p><a href="{$confirmUrl}" style="padding:10px 20px; background:#667eea; color:#fff; text-decoration:none;">Подтвердить</a></p>
</body>
</html>
HTML;
    }
}

class PetRegistrationHandler
{
    private SendsayClient $sendsayClient;
    private array $allowedCategories = ['кот', 'собака', 'грызун', 'рыбки', 'другое'];

    public function __construct(SendsayClient $sendsayClient)
    {
        $this->sendsayClient = $sendsayClient;
    }

    public function handle(array $formData): array
    {
        try {
            $validated = $this->validate($formData);
            $confirmToken = $this->generateConfirmToken();
            //$comment = "Питомец: {$validated['pet_name']}, категория: {$validated['pet_category']}, токен: {$confirmToken}";

            $createMember = $this->sendsayClient->createOrUpdateMember($validated['email'], $validated['name'], $validated['pet_name'], $validated['pet_category'], $confirmToken);
            $confirmUrl = $this->buildConfirmUrl($confirmToken);
            $sendTriggerEmail = $this->sendsayClient->sendTriggerEmail($validated['email'], $confirmUrl);

            return [
                'success' => true,
                'message' => 'Регистрация успешна! Проверьте email для подтверждения.',
                'createMember' => $createMember,
                'confirmUrl' => $confirmUrl,
                'sendTriggerEmail' => $sendTriggerEmail,
            ];

        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Ошибка: ' . $e->getMessage()];
        }
    }

    private function validate(array $data): array
    {
        $errors = [];
        if (empty($data['name']) || mb_strlen(trim($data['name'])) < 2) $errors[] = 'Имя обязательно и минимум 2 символа';
        if (empty($data['email']) || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Некорректный email';
        if (empty($data['pet_category']) || !in_array($data['pet_category'], $this->allowedCategories, true)) $errors[] = 'Выберите корректную категорию питомца';
        if (empty($data['pet_name']) || mb_strlen(trim($data['pet_name'])) < 2) $errors[] = 'Имя питомца минимум 2 символа';
        if ($errors) throw new InvalidArgumentException(implode('. ', $errors));

        return [
            'name' => trim($data['name']),
            'email' => trim(strtolower($data['email'])),
            'pet_category' => $data['pet_category'],
            'pet_name' => trim($data['pet_name']),
        ];
    }

    private function generateConfirmToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function buildConfirmUrl(string $token): string
    {
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return "{$protocol}://{$host}/confirm.php?token=" . urlencode($token);
    }
}


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData = [
        'name' => $_POST['name'] ?? '',
        'email' => $_POST['email'] ?? '',
        'pet_category' => $_POST['pet_category'] ?? '',
        'pet_name' => $_POST['pet_name'] ?? '',
    ];

    $sendsayClient = new SendsayClient(SENDSAY_ACCOUNT, SENDSAY_API_KEY);
    $handler = new PetRegistrationHandler($sendsayClient);
    $result = $handler->handle($formData);

    header('Content-Type: application/json');
    http_response_code($result['success'] ? 200 : 400);
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Регистрация питомца</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, Cantarell, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .container {
            background: white;
            padding: 40px;
            border-radius: 12px;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.2);
            max-width: 500px;
            width: 100%;
        }

        h1 {
            color: #333;
            margin-bottom: 10px;
            text-align: center;
            font-size: 28px;
        }

        .subtitle {
            color: #666;
            text-align: center;
            margin-bottom: 30px;
            font-size: 14px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        label {
            display: block;
            margin-bottom: 8px;
            color: #555;
            font-weight: 500;
            font-size: 14px;
        }

        label .required {
            color: #e74c3c;
        }

        input, select {
            width: 100%;
            padding: 12px 15px;
            border: 2px solid #e0e0e0;
            border-radius: 6px;
            font-size: 14px;
            transition: all 0.3s ease;
            font-family: inherit;
        }

        input:focus, select:focus {
            outline: none;
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }

        select {
            cursor: pointer;
            background-color: white;
        }

        button {
            width: 100%;
            padding: 14px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            margin-top: 10px;
        }

        button:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);
        }

        button:active:not(:disabled) {
            transform: translateY(0);
        }

        button:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .message {
            padding: 15px;
            border-radius: 6px;
            margin-top: 20px;
            display: none;
            font-size: 14px;
            line-height: 1.5;
        }

        .message.success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }

        .message.error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }

        .message.show {
            display: block;
            animation: slideIn 0.3s ease;
        }

        @keyframes slideIn {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
</head>
<body>
<div class="container">
    <h1>Регистрация питомца</h1>
    <p class="subtitle">Заполните форму для регистрации вашего питомца</p>

    <form id="petForm">
        <div class="form-group">
            <label for="name">
                Ваше имя <span class="required">*</span>
            </label>
            <input
                    type="text"
                    id="name"
                    name="name"
                    placeholder="Введите ваше имя"
                    required
                    minlength="2"
            >
        </div>

        <div class="form-group">
            <label for="email">
                Email <span class="required">*</span>
            </label>
            <input
                    type="email"
                    id="email"
                    name="email"
                    placeholder="example@mail.com"
                    required
            >
        </div>

        <div class="form-group">
            <label for="pet_category">
                Категория питомца <span class="required">*</span>
            </label>
            <select id="pet_category" name="pet_category" required>
                <option value="">Выберите категорию</option>
                <option value="кот">Кот</option>
                <option value="собака">Собака</option>
                <option value="грызун">Грызун</option>
                <option value="рыбки">Рыбки</option>
                <option value="другое">Другое</option>
            </select>
        </div>

        <div class="form-group">
            <label for="pet_name">
                Имя питомца <span class="required">*</span>
            </label>
            <input
                    type="text"
                    id="gthtlfpet_name"
                    name="pet_name"
                    placeholder="Как зовут вашего питомца?"
                    required
                    minlength="2"
            >
        </div>

        <button type="submit" id="submitBtn">
            Зарегистрировать питомца
        </button>
    </form>

    <div id="message" class="message"></div>
</div>

<script>
    const form = document.getElementById('petForm');
    const submitBtn = document.getElementById('submitBtn');
    const messageBox = document.getElementById('message');

    form.addEventListener('submit', async (e) => {
        e.preventDefault();

        // Блокируем кнопку и меняем текст
        submitBtn.disabled = true;
        submitBtn.textContent = 'Отправка...';
        messageBox.classList.remove('show');

        const formData = new FormData(form);

        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                body: formData
            });

            const result = await response.json();

            // Показываем сообщение
            messageBox.textContent = result.message;
            messageBox.className = 'message ' + (result.success ? 'success' : 'error');
            messageBox.classList.add('show');

            // Если успешно - очищаем форму
            if (result.success) {
                form.reset();
            }

        } catch (error) {
            messageBox.textContent = 'Произошла ошибка при отправке формы. Попробуйте позже.';
            messageBox.className = 'message error';
            messageBox.classList.add('show');
        } finally {
            // Разблокируем кнопку
            submitBtn.disabled = false;
            submitBtn.textContent = 'Зарегистрировать питомца';
        }
    });
</script>
</body>
</html>
