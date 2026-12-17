# Changelog

## [1.2.1](https://github.com/chenasraf/nextcloud-habitica/compare/v1.2.0...v1.2.1) (2026-12-17)


### Bug Fixes

* **app:** pages will now load faster in the browser ([259fa52](https://github.com/chenasraf/nextcloud-habitica/commit/259fa525756c2f864c9dbc97ec0f6508d26d0962))

## [1.2.0](https://github.com/chenasraf/nextcloud-habitica/compare/v1.1.0...v1.2.0) (2026-12-16)


### Features

* **activity:** say whether a completion came from Nextcloud or Habitica ([0c687d9](https://github.com/chenasraf/nextcloud-habitica/commit/0c687d986dd283501a67c809089f2608d379a11a))
* **activity:** show an icon for each kind of activity ([a1159fe](https://github.com/chenasraf/nextcloud-habitica/commit/a1159fec662ba18386cad6e3f0ccd5b34752a190))


### Bug Fixes

* **dailies:** only treat an occurrence as missed when Habitica counted it ([f3aa715](https://github.com/chenasraf/nextcloud-habitica/commit/f3aa7151ee2019d125e069c7ff3d0ac1a9aac00a))
* **openapi:** regenerate spec when appinfo/info.xml changes ([74a2d5e](https://github.com/chenasraf/nextcloud-habitica/commit/74a2d5e03ed2ea5cb32801635243115c36507981))

## [1.1.0](https://github.com/chenasraf/nextcloud-habitica/compare/v1.0.0...v1.1.0) (2026-12-06)


### Features

* **app:** add navigation with dashboard, sync and settings pages ([dab2672](https://github.com/chenasraf/nextcloud-habitica/commit/dab267263ec740ef1408afd78a2222e6c52514e9))
* **app:** guide new users through connecting and their first sync ([56707b4](https://github.com/chenasraf/nextcloud-habitica/commit/56707b4e9d2d211e94c585dd5176b40bd8a88788))
* **dashboard:** show recent webhook deliveries and check the webhook on demand ([d086df0](https://github.com/chenasraf/nextcloud-habitica/commit/d086df08fdd4bb3e62fa81fc77cbc5ee024f67aa))
* **dashboard:** show your character's strength, intelligence, constitution and perception ([7518924](https://github.com/chenasraf/nextcloud-habitica/commit/75189249878105738afc4f93a5f28e02096592df))
* **dashboard:** show your Habitica avatar ([1596005](https://github.com/chenasraf/nextcloud-habitica/commit/15960052366305792fb9a191cafa1893eaad906d))
* **dashboard:** show your Habitica character, stats and party quest ([d10d486](https://github.com/chenasraf/nextcloud-habitica/commit/d10d486f4f029d1d452c2bdeb94765d242902553))
* **sync:** adding or removing a repeat swaps the task between a To-Do and a Daily ([f798334](https://github.com/chenasraf/nextcloud-habitica/commit/f798334e54bc89d8c702cdf5186bc2d9662ce126))
* **sync:** completing a Daily in Habitica moves its task to the next occurrence ([1771932](https://github.com/chenasraf/nextcloud-habitica/commit/1771932a9662fbcc5a85ecc746ab69ac2adeab2a))
* **sync:** deleting or moving a Daily or its recurring task updates the other side ([abbe47d](https://github.com/chenasraf/nextcloud-habitica/commit/abbe47dbb14676958e63fa9c5065d16fc27520d7))
* **sync:** move missed Dailies to their next occurrence and note them on the dashboard ([f59d1d5](https://github.com/chenasraf/nextcloud-habitica/commit/f59d1d5bf22d3006d96a087f3e2a5bd01bd150a4))
* **sync:** reset links and pair tasks again after a review ([9a06828](https://github.com/chenasraf/nextcloud-habitica/commit/9a06828cedd8a0b4dccd025a6752bb5f940faa93))
* **sync:** show your Habitica Dailies as recurring tasks in Nextcloud ([d933a4d](https://github.com/chenasraf/nextcloud-habitica/commit/d933a4d523485b03acc6609f7fb6219a54b035e1))
* **sync:** stop a Daily being due when its recurring task's series ends ([7763472](https://github.com/chenasraf/nextcloud-habitica/commit/77634727bc9362b8b1093a851c09ddc7ae3430be))
* **sync:** sync Daily checklists with subtasks and start them fresh each day ([b7c6894](https://github.com/chenasraf/nextcloud-habitica/commit/b7c6894458572aa130bf141cdec315bda2018221))
* **sync:** sync reminders between Dailies and recurring tasks ([543697f](https://github.com/chenasraf/nextcloud-habitica/commit/543697f104efc115914f5b527ebcf1eeb07bb353))
* **sync:** ticking a recurring task in Nextcloud scores its Daily in Habitica ([d39ff76](https://github.com/chenasraf/nextcloud-habitica/commit/d39ff762117cf97956efb710c8871f3f9257d5fe))
* **sync:** turn recurring tasks in Nextcloud into Habitica Dailies ([f7f73ec](https://github.com/chenasraf/nextcloud-habitica/commit/f7f73ecb66d88822d5a50fcb3b7e5cce5d38d78d))


### Bug Fixes

* **app:** show quotes and ampersands in activity and names as they are ([6657ec0](https://github.com/chenasraf/nextcloud-habitica/commit/6657ec08445f67439c634140fb8cb94d3476d197))
* **sync:** a Daily ticked before your Habitica day starts counts for the new day ([745b245](https://github.com/chenasraf/nextcloud-habitica/commit/745b2451fa60cf5a1580596e04666efc337480c9))
* **sync:** never lose a task edit when pushing it to Habitica fails ([0e0f2dd](https://github.com/chenasraf/nextcloud-habitica/commit/0e0f2dd1aa73defe20e099caef536c763127c414))
* **sync:** swapping a task between a To-Do and a Daily keeps its alias and checklist ([a466cdf](https://github.com/chenasraf/nextcloud-habitica/commit/a466cdf89963fed035a21bc1c68c84e7d556c8d4))

## 1.0.0 (2026-12-03)


### Features

* **dashboard:** show recent sync activity and what completing tasks earned ([1b86695](https://github.com/chenasraf/nextcloud-habitica/commit/1b866955535421235000855fe4321b3f8324db6a))
* poc for habitica sync ([7bc0037](https://github.com/chenasraf/nextcloud-habitica/commit/7bc00379cbf7102ca4738175272c8d974ed1e78f))
* settings view + save habitica credentials ([b66ffc3](https://github.com/chenasraf/nextcloud-habitica/commit/b66ffc35e5d1d9ee7d0670e9fde0c09d081d570a))
* **settings:** allow choosing which task lists sync with Habitica ([af801fc](https://github.com/chenasraf/nextcloud-habitica/commit/af801fcba4f9126072ce99a537dcf64fa99b139b))
* **settings:** show which Habitica account is connected and allow disconnecting it ([08b5be4](https://github.com/chenasraf/nextcloud-habitica/commit/08b5be405944992254d5fbe054ce1256f5030b75))
* **sync:** add new tasks to Habitica and show the sync status on the app page ([cb155e1](https://github.com/chenasraf/nextcloud-habitica/commit/cb155e16f42d8d6167435f94176ac796410d3ba9))
* **sync:** add To-Dos created in Habitica to the matching task list ([cdc40cf](https://github.com/chenasraf/nextcloud-habitica/commit/cdc40cf318e6bf233bb5a50f9e4ee19fa81bf09e))
* **sync:** changes made in Habitica now show up within seconds ([5d037ee](https://github.com/chenasraf/nextcloud-habitica/commit/5d037eeaa380af91aab2a5aadc8df18cd563a4f6))
* **sync:** deleting an unfinished task or To-Do now removes it on the other side too ([096ec38](https://github.com/chenasraf/nextcloud-habitica/commit/096ec3811e2fbb1f9e66b0a64e33107f6466cb36))
* **sync:** keep task names, notes and completion in step with Habitica, and score finished tasks ([3ab4f79](https://github.com/chenasraf/nextcloud-habitica/commit/3ab4f791ef09a6e7be7ea5359888cd30c7c33f21))
* **sync:** show what the first sync of a task list will do before it starts ([cc621f1](https://github.com/chenasraf/nextcloud-habitica/commit/cc621f102733a96ec210d4f637a7f03e59bde2a9))
* **sync:** sync due dates and reminders with Habitica ([0868f55](https://github.com/chenasraf/nextcloud-habitica/commit/0868f556c7f4452346d0d8794ac573ef4943873c))
* **sync:** sync subtasks with Habitica checklist items ([842ca28](https://github.com/chenasraf/nextcloud-habitica/commit/842ca28c7f3d5bc53e11b5337c9398602de5d9ff))
* **sync:** sync task categories with Habitica tags ([ca0a070](https://github.com/chenasraf/nextcloud-habitica/commit/ca0a070b0e2ee59fea4d41b1ef65c1eff6221bce))
* **sync:** sync task priority with Habitica difficulty, and allow choosing how they match ([f997b54](https://github.com/chenasraf/nextcloud-habitica/commit/f997b545d29d1c2993f0ee8be45eb15255d7b49d))
* **sync:** sync with Habitica automatically in the background, and show why a sync failed ([d8c1fc5](https://github.com/chenasraf/nextcloud-habitica/commit/d8c1fc5bfd2ef99d2ff8027fabbb6cfb599f6e21))
* **sync:** tasks you change in Nextcloud now reach Habitica right away ([8026c94](https://github.com/chenasraf/nextcloud-habitica/commit/8026c94981352f0b12cc56ceb175bd6da5667c9f))


### Bug Fixes

* **ci:** pass static analysis and tests on every supported server version ([2b7a377](https://github.com/chenasraf/nextcloud-habitica/commit/2b7a377eedfc783db231bc596b064e682374236b))
* **sync:** leave 30 seconds between Habitica requests in the background sync ([aefc4e8](https://github.com/chenasraf/nextcloud-habitica/commit/aefc4e8015125c0d2392ade6e5ba07e0129d51a4))
