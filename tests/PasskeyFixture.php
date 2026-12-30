<?php
declare(strict_types=1);

use CBOR\{ByteStringObject,Encoder,MapObject};
use Drengi\Passkeys;

// A new in-memory P-256 credential for each test. No device, network or saved private key.
final class PasskeyFixture
{
    public const ORIGIN = 'https://drengi.example.com';
    public readonly string $browser;
    private OpenSSLAsymmetricKey $key;
    private string $id;
    private string $handle;
    private int $counter = 0;

    public function __construct()
    {
        $this->browser = bin2hex(random_bytes(32));
        $this->key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
        $this->id = random_bytes(32);
    }

    private static function encode(string $s): string
    {
        return sodium_bin2base64($s,SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public function response(Passkeys $keys, array $input, bool $uv=true, string $origin=self::ORIGIN,
        string $rp='drengi.example.com',bool $crossOrigin=false): array
    {
        $options = $keys->begin($input,$this->browser);
        $challenge = $options['challenge'];
        $create = isset($options['rp']);
        $type = $create ? 'webauthn.create' : 'webauthn.get';
        $client = json_encode(compact('type','challenge','origin','crossOrigin'),JSON_THROW_ON_ERROR);
        $response = ['clientDataJSON'=>self::encode($client)];
        $flags = 1 | ($uv ? 4 : 0) | ($create ? 64 : 0);
        $data = hash('sha256',$rp,true).pack('CN',$flags,++$this->counter);
        if ($create) {
            $this->handle = $options['user']['id'];
            $ec = openssl_pkey_get_details($this->key)['ec'];
            $cbor = new Encoder();
            $public = $cbor->encode([1=>2,3=>-7,-1=>1,-2=>new ByteStringObject($ec['x']),-3=>new ByteStringObject($ec['y'])]);
            $data .= str_repeat("\0",16).pack('n',strlen($this->id)).$this->id.$public;
            $response['attestationObject'] = self::encode($cbor->encode([
                'fmt'=>'none','attStmt'=>new MapObject(),'authData'=>new ByteStringObject($data)]));
        } else {
            openssl_sign($data.hash('sha256',$client,true),$signature,$this->key,OPENSSL_ALGO_SHA256);
            $response += ['authenticatorData'=>self::encode($data),'signature'=>self::encode($signature),'userHandle'=>$this->handle];
        }
        $id = self::encode($this->id);
        return $input+['challenge'=>$challenge,'credential'=>['type'=>'public-key','id'=>$id,'rawId'=>$id,'response'=>$response]];
    }
}
