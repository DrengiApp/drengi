import type {Component} from 'vue'
import rawVersion from '../VERSION?raw'

// Only the build can supply these components. Never import code from a configured URL.
type Extension={
  bookTitle:string;adminTitle:string;book:Component;admin:Component;header:Component;transfer?:Component
  displayVersion?:(build:string)=>string
}
export const extension=Object.values(import.meta.glob<Extension>('./LocalExtension.ts',{eager:true,import:'default'}))[0]
export const build=rawVersion.trim()
export const displayVersion=(value:string)=>extension?.displayVersion?.(value)??value
export const version=displayVersion(build)
