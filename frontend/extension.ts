import type {Component} from 'vue'

// Only the build can supply these components. Never import code from a configured URL.
type Extension={bookTitle:string;adminTitle:string;book:Component;admin:Component;header:Component}
export const extension=Object.values(import.meta.glob<Extension>('./LocalExtension.ts',{eager:true,import:'default'}))[0]
