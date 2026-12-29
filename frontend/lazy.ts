import {defineAsyncComponent,defineComponent,h,type Component,type PropType} from 'vue'
import Modal from './Modal.vue'

// Keep a dialog closable even if a new deployment has replaced its JS file.
const status=defineComponent({
  inheritAttrs:false,
  props:{error:Error,onClose:Function as PropType<()=>void>},
  setup(props){
    const message=()=>props.error
      ? h('p',{class:'warn',role:'alert'},'Не удалось загрузить раздел. Проверь связь. Если Дреньги обновились, сохрани введённые данные и перезагрузи страницу.')
      : h('p',{class:'muted',role:'status'},'Открываю раздел…')
    return ()=>props.onClose?h(Modal,{title:'Дреньги',onClose:props.onClose},message):message()
  }
})

export function lazy<T extends Component>(loader:()=>Promise<{default:T}>){
  return defineAsyncComponent<T>({loader,delay:0,loadingComponent:status,errorComponent:status})
}
