(function (window) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createStore(initialState) {
    var state = initialState || {};
    var listeners = [];

    function getState() {
      return state;
    }

    function subscribe(listener) {
      listeners.push(listener);

      return function unsubscribe() {
        listeners = listeners.filter(function (entry) {
          return entry !== listener;
        });
      };
    }

    function setState(nextState) {
      var index;

      state = Object.assign({}, state, nextState);

      for (index = 0; index < listeners.length; index += 1) {
        listeners[index](state);
      }
    }

    return {
      getState: getState,
      subscribe: subscribe,
      setState: setState
    };
  }

  namespace.createStore = createStore;
})(window);
