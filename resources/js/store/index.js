import Vue from 'vue'
import Vuex from 'vuex'
import state, { initialTenantState } from './state'
import actions from './actions'
import mutations from './mutations'

Vue.use(Vuex)

export function createModuleStore() {
    return new Vuex.Store({ state: initialTenantState(), actions, mutations })
}

export default new Vuex.Store({
  state,
  actions,
  mutations
})
/* state?: S;
  getters?: GetterTree<S, S>;
  actions?: ActionTree<S, S>;
  mutations?: MutationTree<S>;
  modules?: ModuleTree<S>;
  plugins?: Plugin<S>[];
  strict?: boolean; */
