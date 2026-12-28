/**
 * Safari doesn't focus a button that's pressed. The focus goes to the message around it instead (tabindex="-1"). Flarum's dropdown takes
 * that for leaving the menu and closes it before the click arrives, so Edit and Delete did nothing there. Without the press's own
 * effect the focus stays where it is, and the click still comes.
 */
export default function keepMenusOpen() {
  document.addEventListener('mousedown', (e) => {
    if (e.target instanceof Element && e.target.closest('.MessageStream-item .Dropdown button')) e.preventDefault();
  });
}
