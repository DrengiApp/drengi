import {api,Failure} from './model'

export const supportsKeys=!!(window.isSecureContext && window.PublicKeyCredential &&
  typeof PublicKeyCredential.parseCreationOptionsFromJSON==='function' &&
  typeof PublicKeyCredential.parseRequestOptionsFromJSON==='function' && typeof PublicKeyCredential.prototype.toJSON==='function')

export async function passkey(intent:'signup'|'add'|'login'|'reauth',data:object={},signal?:AbortSignal,chosen?:()=>void){
  if(!supportsKeys)throw new Failure('Обнови браузер для работы с ключами доступа.')
  const options=await api('passkeyStart',{intent,...data},signal)
  signal?.throwIfAborted()
  let credential
  try{
    credential='rp' in options ?
      await navigator.credentials.create({publicKey:PublicKeyCredential.parseCreationOptionsFromJSON(options)}):
      await navigator.credentials.get({publicKey:PublicKeyCredential.parseRequestOptionsFromJSON(options),
        mediation:signal?'conditional':'optional',signal})
  }catch(e){
    if(e instanceof DOMException && e.name==='InvalidStateError')throw new Failure('Это хранилище уже содержит ключ. Выбери другое.')
    throw new Failure('Не удалось использовать ключ. Повтори попытку или выбери другой способ.')
  }
  signal?.throwIfAborted()
  if(!credential)throw new Failure('Выбор ключа отменён.')
  // Stop autofill once a credential is selected. The server may rotate the session during this request.
  chosen?.()
  return api('passkeyFinish',{...data,intent,challenge:options.challenge,credential})
}
