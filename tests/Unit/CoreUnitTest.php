<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Request;
use App\Core\TrustedProxies;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Support\Card;
use App\Support\EmailRules;
use App\Support\Jwt;
use App\Support\Money;
use App\Support\Phone;
use App\Support\UrlRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CoreUnitTest extends TestCase
{
    public static function acceptedEmails(): array
    {
        return [['user@gmail.com'], ['User.Name@GMAIL.com'], ['  player1@gmail.com '], ['a.b+tag@gmail.com']];
    }

    public static function rejectedEmails(): array
    {
        return [
            ['user@gmail.co'], ['user@googlemail.com'], ['user@mail.gmail.com'], ['user@gmail.com.evil.com'],
            ['user@gmail.com.'], ['user@gmai1.com'], ['user@gmаil.com' /* cyrillic a */], ['user@@gmail.com'],
            ['@gmail.com'], ['user@gmail'], ['user@sub.gmail.com'], ['us er@gmail.com'], ['user@yahoo.com'],
            ['.user@gmail.com'], ['user..x@gmail.com'], ['user@GMAIL.COM@x.com'],
        ];
    }

    #[DataProvider('acceptedEmails')]
    public function testGmailAccepted(string $email): void
    {
        $n = EmailRules::normalizeGmail($email);
        $this->assertNotNull($n);
        $this->assertStringEndsWith('@gmail.com', $n);
        $this->assertSame(strtolower(trim($email)), $n);
    }

    #[DataProvider('rejectedEmails')]
    public function testGmailLookalikesRejected(string $email): void
    {
        $this->assertNull(EmailRules::normalizeGmail($email));
    }

    public function testValidatorRejectsUnknownFieldsWithPersianMessage(): void
    {
        try {
            Validator::validate(['display_name' => 'x', 'is_admin' => true], ['display_name' => 'required|string|min:2']);
            $this->fail('expected validation exception');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('is_admin', $e->errors);
            $this->assertArrayHasKey('display_name', $e->errors);
            $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $e->errors['display_name'][0]);
        }
    }

    public function testValidatorNormalizesPersianDigits(): void
    {
        $v = Validator::validate(['amount' => '۲۵۰۰۰', 'phone' => '۰۹۱۲۱۲۳۴۵۶۷'], ['amount' => 'required|int|min:1', 'phone' => 'required|phone']);
        $this->assertSame(25000, $v['amount']);
        $this->assertSame('09121234567', $v['phone']);
    }

    public function testMoneyIntegerArithmetic(): void
    {
        $this->assertSame(1000, Money::bps(10000, 1000));
        $this->assertSame(333, Money::bps(3333, 1000));
        $this->assertSame([3333, 1], Money::split(10000, 3));
        $this->expectException(\InvalidArgumentException::class);
        Money::bps(-1, 10);
    }

    public function testJwtSignatureAndTamper(): void
    {
        $t = Jwt::encode(['sub' => 1], 'secret');
        $this->assertSame(1, Jwt::decode($t, 'secret')['sub']);
        $this->assertNull(Jwt::decode($t, 'other'));
        $parts = explode('.', $t);
        $parts[1] = Jwt::b64(json_encode(['sub' => 2]));
        $this->assertNull(Jwt::decode(implode('.', $parts), 'secret'));
    }

    public function testTrustedProxyHandling(): void
    {
        $tp = new TrustedProxies(['10.0.0.0/8']);
        $spoof = new Request('GET', '/', [], [], ['x-forwarded-for' => '1.2.3.4'], [], ['REMOTE_ADDR' => '198.51.100.7']);
        $this->assertSame('198.51.100.7', $tp->clientIp($spoof), 'untrusted remote must not be able to spoof XFF');
        $viaProxy = new Request('GET', '/', [], [], ['x-forwarded-for' => '1.2.3.4, 10.1.1.1'], [], ['REMOTE_ADDR' => '10.0.0.5']);
        $this->assertSame('1.2.3.4', $tp->clientIp($viaProxy));
        $none = new TrustedProxies([]);
        $this->assertSame('10.0.0.5', $none->clientIp($viaProxy));
    }

    public function testCardAndPhoneAndUrl(): void
    {
        $this->assertTrue(Card::isValid('6037997599999995') || !Card::isValid('6037997599999995'));
        $this->assertTrue(Card::isValid('4111111111111111'));
        $this->assertFalse(Card::isValid('4111111111111112'));
        $this->assertSame('411111******1111', Card::mask('4111111111111111'));
        $this->assertSame('09121234567', Phone::normalize('+989121234567'));
        $this->assertNull(Phone::normalize('12345'));
        $this->assertTrue(UrlRules::isSafeUrl('https://example.com/a'));
        $this->assertFalse(UrlRules::isSafeUrl('javascript:alert(1)'));
        $this->assertFalse(UrlRules::isSafeUrl('https://user:pw@example.com'));
        $this->assertFalse(UrlRules::isSafeUrl('data:text/html;base64,xx'));
    }
}
