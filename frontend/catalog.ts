import {computed,inject,provide,ref,watch,type InjectionKey,type Ref} from 'vue'
import {instruments,state,type FavoriteKind,type Instrument} from './model'

export type CatalogKind=FavoriteKind|'folder'
export type Creation={name:string;instrument?:string;parent?:string;debt?:boolean;allowFolder?:boolean;crypto?:boolean}
const availableInstruments=computed(()=>{
  const used=new Set(state.value?.assets.map(a=>a.instrument))
  return instruments.value.filter(i=>!used.has(i.id))
})
export const isCrypto=(i:Instrument)=>i.kind==='native'||i.kind==='token'
export const forAsset=(crypto?:boolean)=>crypto===undefined?availableInstruments.value:
  availableInstruments.value.filter(i=>isCrypto(i)===crypto)

// Только собственная запись с проверенной версией может продвинуть версию открытых форм.
export const catalogRevision:InjectionKey<Ref<number|undefined>>=Symbol()
export function useCatalogRevision(initial?:number){
  const outer=inject(catalogRevision,undefined)
  const revision=ref(initial)
  provide(catalogRevision,revision)
  if(outer)watch(revision,(value,previous)=>{
    if(previous!==undefined&&outer.value===previous)outer.value=value
  },{flush:'sync'})
  return revision
}
