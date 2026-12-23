import { createApp } from 'vue'
import App from './App.vue'
import './style.css'

createApp(App).mount('#app')

// Closing the Android keyboard can leave the input focused. Only reclaim space
// while the viewport has actually shrunk, ignoring zoom and orientation changes.
const viewport=window.visualViewport
if(viewport && matchMedia('(pointer:coarse)').matches){
  const root=document.documentElement
  let width=innerWidth, height=innerHeight
  let restore:number|undefined, adjusted=0
  viewport.addEventListener('resize',()=>{
    if(Math.abs(viewport.scale-1)>.01)return
    const field=document.activeElement
    const typing=width===innerWidth && height-viewport.height>120 &&
      (root.classList.contains('typing') || field?.matches('input,textarea'))
    root.classList.toggle('typing',!!typing)
    if(!typing){
      width=innerWidth;height=innerHeight
      root.style.removeProperty('--visible-height')
      if(restore!==undefined && scrollY<=adjusted+1)window.scrollTo(0,restore)
      restore=undefined
      return
    }
    // Browsers honoring interactive-widget already resize 100dvh.
    root.style.setProperty('--visible-height',viewport.height<innerHeight-1?viewport.height+'px':'')
    const form=field?.closest('.composer.panel')
    if(!form || !field || field.closest('dialog'))return
    const end=form.querySelector('.create')!.getBoundingClientRect().bottom+10
    if(end<=viewport.height)return
    const start=[form.querySelector('.modes'),form.querySelector('.form-date'),field.closest('.part,.fee')]
      .find(el=>el && end-el.getBoundingClientRect().top<=viewport.height-8) || field.closest('.amount-shell') || field
    if(start.getBoundingClientRect().top>8){
      restore??=scrollY
      start.scrollIntoView({block:'start'})
      adjusted=scrollY
    }
  })
}
